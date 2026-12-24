<?php

namespace Tests\Feature;

use App\Actions\ImportJobFeed;
use App\Actions\SaveJobPosting;
use App\Enums\JobFeedProblem;
use App\Enums\JobSource;
use App\Models\Application;
use App\Models\FitAssessment;
use App\Models\JobFeed;
use App\Models\JobPosting;
use App\Models\User;
use App\Support\CurrentUser;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class JobFeedTest extends TestCase
{
    use RefreshDatabase;

    private const string KEY = 'synthetic-key';

    private User $admin;

    private User $user;

    /** @var list<mixed> What each page answers, in order. */
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->answer((int) $request['page']));
        $this->travelTo('2027-01-15 12:00:00');
        config(['services.itjobs.key' => self::KEY]);
        [$this->admin, $this->user] = $this->createTwoUsers();
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->feed()->turn(true, $this->admin);
    }

    public function test_an_import_reads_every_page_with_all_the_fields(): void
    {
        $this->pages = [
            $this->page(3, $this->offer(1, [
                'title' => 'Programador(a) &amp; Analista',
                'body' => '<p>Olá</p><ul><li>PHP</li></ul><script>alert(1)</script>',
                'workModel' => 2,
                'contracts' => [['id' => '2', 'name' => 'Contrato sem termo']],
                'locations' => [['id' => '14', 'name' => 'Lisboa'], ['id' => '18', 'name' => 'Porto']],
                'salaryMin' => 30000, 'salaryMax' => 42000,
                'publishedAt' => '2026-07-01 00:30:00',
                'url' => 'https://www.itjobs.pt/oferta/1/programador',
            ]), $this->offer(2)),
            $this->page(3, $this->offer(3, [
                'workModel' => 1,
                'contracts' => [['id' => '4', 'name' => 'Prestação de Serviços']],
                'locations' => [['id' => '29', 'name' => 'Internacional']],
                'url' => 'https://outro.example/x',
            ])),
        ];
        $this->import();

        $this->assertRun(null, ['read' => 3, 'created' => 3]);
        [$first, $second, $third] = $this->feed()->jobs()->orderBy('external_id')->get();
        $this->assertSame([
            'user_id' => null, 'source' => 'itjobs', 'external_id' => '1', 'url' => 'https://www.itjobs.pt/oferta/1/programador',
            'title' => 'Programador(a) & Analista', 'company' => 'Empresa Exemplo', 'location' => 'Lisboa / Porto', 'country' => 'PT',
            'work_mode' => 'hybrid', 'contract_type' => 'full_time', 'salary_currency' => 'EUR', 'salary_period' => 'year',
            'description' => "Olá\n\n• PHP", 'published_at' => '2026-06-30 23:30:00', 'closed_at' => null,
        ], array_intersect_key($first->getRawOriginal(), array_flip([
            'user_id', 'source', 'external_id', 'url', 'title', 'company', 'location', 'country', 'work_mode', 'contract_type',
            'salary_currency', 'salary_period', 'description', 'published_at', 'closed_at',
        ])));
        $this->assertSame(['30000.00', '42000.00'], [$first->salary_min, $first->salary_max]);
        $this->assertNull($second->salary_min);
        $this->assertNull($second->salary_currency);
        $this->assertSame([null, 'remote', 'contractor'], [$third->country, $third->work_mode?->value, $third->contract_type?->value]);
        $this->assertSame('https://www.itjobs.pt/oferta/3/programadora', $third->url);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['api_key'] === self::KEY && str_starts_with($request->url(), 'https://api.itjobs.pt/job/list.json?'));
        Sleep::assertSleptTimes(1);
    }

    public function test_a_second_import_updates_adds_and_closes_without_duplicates(): void
    {
        $this->pages = [$this->page(3, $this->offer(1, ['salaryMin' => 30000]), $this->offer(2)), $this->page(3, $this->offer(3))];
        $this->import();
        $ids = $this->feed()->jobs()->pluck('id', 'external_id');

        // The same again changes nothing.
        $this->import();
        $this->assertRun(null, ['read' => 3]);

        $this->travel(1)->day();
        $this->pages = [$this->page(3, $this->offer(1, ['title' => 'Título novo']), $this->offer(3), $this->offer(4))];
        $this->import();

        $this->assertRun(null, ['read' => 3, 'created' => 1, 'updated' => 1, 'closed' => 1]);
        $this->assertDatabaseCount('job_postings', 4);
        $changed = $this->job(1);
        $this->assertSame([$ids[1], 'Título novo', null, null], [$changed->id, $changed->title, $changed->salary_min, $changed->salary_period]);
        $this->assertSame('2027-01-16 12:00:00', $this->job(2)->getRawOriginal('closed_at'));

        // It is back at the source.
        $this->pages = [$this->page(4, ...array_map($this->offer(...), [1, 2, 3, 4]))];
        $this->import();
        $this->assertNull($this->job(2)->closed_at);
        $this->assertSame($ids[2], $this->job(2)->id);
    }

    public function test_a_failure_on_page_two_keeps_page_one_and_closes_nothing(): void
    {
        $this->pages = [$this->page(3, $this->offer(1), $this->offer(2), $this->offer(3))];
        $this->import();

        foreach ([Http::response('', 500), new ConnectionException('api_key='.self::KEY), Http::response('<html>'), Http::response(['total' => 3, 'results' => [['title' => 'x']]])] as $failure) {
            $this->pages = [$this->page(3, $this->offer(1, ['title' => 'Mudou '.$this->feed()->failures])), $failure];
            $this->import();

            $this->assertRun(null, ['read' => 1, 'updated' => 1], partial: true);
            $this->assertSame(0, $this->feed()->jobs()->whereNotNull('closed_at')->count());
            $this->assertSame(3, $this->feed()->jobs()->count());
        }
    }

    public function test_a_list_that_changes_while_it_is_read_closes_nothing(): void
    {
        $this->pages = [$this->page(3, $this->offer(1), $this->offer(2), $this->offer(3))];
        $this->import();

        // One was removed at the source, so another moved to a page already read.
        foreach ([[$this->page(3, $this->offer(1)), $this->page(2, $this->offer(3))], [$this->page(3, $this->offer(1)), $this->page(3)], [$this->page(3, $this->offer(1)), $this->page(3, $this->offer(1))]] as $pages) {
            $this->pages = $pages;
            $this->import();
            $this->assertSame(JobFeedProblem::Changed, $this->feed()->problem);
        }

        $this->pages = [$this->page(0)];
        $this->import();
        $this->assertSame(JobFeedProblem::Empty, $this->feed()->problem);
        $this->assertSame(0, $this->feed()->jobs()->whereNotNull('closed_at')->count());
    }

    public function test_an_offer_without_what_a_job_needs_is_skipped_and_not_closed(): void
    {
        $this->pages = [$this->page(2, $this->offer(1), $this->offer(2))];
        $this->import();
        $this->pages = [$this->page(2, $this->offer(1), $this->offer(2, ['title' => '', 'company' => null]))];
        $this->import();

        $this->assertRun(null, ['read' => 2, 'skipped' => 1]);
        $this->assertNull($this->job(2)->closed_at);
        $this->assertSame('Programadora', $this->job(2)->title);
    }

    public function test_a_wrong_key_changes_nothing_and_is_never_written_down(): void
    {
        Log::spy();
        Exceptions::fake();

        foreach ([Http::response(['error' => ['message' => 'Invalid key '.self::KEY]]), Http::response('', 401), Http::response('', 403)] as $refusal) {
            $this->pages = [$refusal];
            $this->import();
            $this->assertRun(JobFeedProblem::Refused, []);
        }

        $this->pages = [new ConnectionException('api_key='.self::KEY)];
        $this->import();
        $this->assertRun(JobFeedProblem::Unreachable, []);

        $this->assertDatabaseCount('job_postings', 0);
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($this->feed()->getRawOriginal()));
        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
    }

    public function test_the_wait_grows_after_each_failure_and_respects_the_source(): void
    {
        $this->pages = [Http::response('', 500)];

        foreach ([1, 2, 4, 8, 16, 24, 24] as $hours) {
            $this->import();
            $this->assertEquals(now()->addHours($hours), $this->feed()->next_run_at);
        }

        $this->pages = [Http::response('', 429, ['Retry-After' => '7200'])];
        $this->feed()->forceFill(['failures' => 0])->save();
        $this->import();
        $this->assertRun(JobFeedProblem::RateLimited, []);
        $this->assertEquals(now()->addHours(2), $this->feed()->next_run_at);

        $this->pages = [$this->page(1, $this->offer(1))];
        $this->import();
        $this->assertSame(0, $this->feed()->failures);
        $this->assertEquals(now()->addHours(6), $this->feed()->next_run_at);
    }

    public function test_the_schedule_only_runs_it_when_it_is_time(): void
    {
        $this->pages = [$this->page(1, $this->offer(1))];

        Artisan::call('jobs:import');
        Artisan::call('jobs:import');
        Http::assertSentCount(1);

        $this->travel(6)->hours();
        $this->travel(1)->minute();
        Artisan::call('jobs:import');
        Http::assertSentCount(2);

        $this->feed()->turn(false, $this->admin);
        $this->travel(1)->day();
        Artisan::call('jobs:import');
        Http::assertSentCount(2);

        $this->feed()->turn(true, $this->admin);
        config(['services.itjobs.key' => '']);
        Artisan::call('jobs:import');
        Http::assertSentCount(2);
    }

    public function test_two_imports_never_overlap(): void
    {
        $this->pages = [$this->page(1, $this->offer(1))];
        $lock = Cache::lock('job-feed-'.$this->feed()->id, 60);
        $lock->get();
        $this->assertFalse(app(ImportJobFeed::class)->handle($this->feed()));
        Http::assertNothingSent();

        $lock->release();
        $this->assertTrue(app(ImportJobFeed::class)->handle($this->feed()));
    }

    public function test_turning_it_off_during_a_run_saves_nothing(): void
    {
        $this->pages = [function () {
            $this->feed()->turn(false, $this->admin);

            return $this->page(1, $this->offer(1));
        }];
        $this->import();

        $this->assertDatabaseCount('job_postings', 0);
    }

    public function test_an_error_in_the_app_is_reported_and_closes_nothing(): void
    {
        Exceptions::fake();
        $this->pages = [$this->page(1, $this->offer(1))];
        $this->import();
        $this->mock(SaveJobPosting::class)->shouldReceive('share')->andThrow(new LogicException('x'));
        $this->pages = [$this->page(1, $this->offer(2))];
        $this->import();

        $this->assertSame(JobFeedProblem::Unexpected, $this->feed()->problem);
        $this->assertNull($this->job(1)->closed_at);
        $this->assertFalse($this->feed()->isRunning());
        Exceptions::assertReported(LogicException::class);
    }

    public function test_everybody_sees_a_shared_job_and_archives_it_only_for_themselves(): void
    {
        $this->pages = [$this->page(1, $this->offer(1))];
        $this->import();
        $job = $this->job(1);

        $this->actingAs($this->user)->get(route('jobs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('job.source', 'itjobs')->where('job.url', 'https://www.itjobs.pt/oferta/1/programadora')->where('job.archived_at', null));
        $this->patch(route('jobs.archive', $job))->assertRedirect();
        $this->patch(route('jobs.archive', $job))->assertRedirect();
        $this->assertListed($this->user, [], archived: 1);
        $this->assertListed($this->admin, [$job->id], archived: 0);

        // The next import does not bring it back, and the other person cannot either.
        $this->import();
        $this->actingAs($this->admin)->patch(route('jobs.restore', $job));
        $this->assertListed($this->user, [], archived: 1);

        $this->actingAs($this->user)->patch(route('jobs.restore', $job));
        $this->assertListed($this->user, [$job->id], archived: 0);
    }

    public function test_a_job_added_by_hand_stays_private_and_untouched(): void
    {
        $own = $this->asUser($this->user, fn () => app(SaveJobPosting::class)->handle(JobSource::Link, [
            'title' => 'Minha', 'company' => 'E', 'description' => 'D', 'url' => 'https://www.itjobs.pt/oferta/1/programadora',
        ]));
        $this->pages = [$this->page(1, $this->offer(1))];
        $this->import();
        $shared = $this->job(1);

        $this->assertListed($this->admin, [$shared->id], archived: 0);
        $this->actingAs($this->admin);
        $this->get(route('jobs.show', $own->id))->assertNotFound();
        $this->patch(route('jobs.archive', $own->id))->assertNotFound();
        $this->assertDatabaseCount('job_archives', 0);

        // Adding a link that is shared opens the shared job. One's own comes first.
        $form = ['title' => 'Outra', 'company' => 'E', 'description' => 'D', 'url' => $own->url];
        $this->post(route('jobs.store'), $form)->assertRedirect(route('jobs.show', $shared));
        $this->actingAs($this->user)->post(route('jobs.store'), $form)->assertRedirect(route('jobs.show', $own));
        $this->assertDatabaseCount('job_postings', 2);
        $this->assertDatabaseHas('job_postings', ['id' => $own->id, 'title' => 'Minha', 'user_id' => $this->user->id]);
        $this->assertSame(1, $this->feed()->jobs()->count());

        // Nor does an import of one person change what everybody sees.
        $found = $this->asUser($this->admin, fn () => app(SaveJobPosting::class)->import(JobSource::LinkedIn, $form));
        $this->assertSame($shared->id, $found->id);
        $this->assertSame('Programadora', $this->job(1)->title);
    }

    public function test_a_closed_job_keeps_its_applications_and_scores_apart_for_each_person(): void
    {
        $this->pages = [$this->page(2, $this->offer(1), $this->offer(2))];
        $this->import();
        $job = $this->job(1);
        $application = $this->asUser($this->user, function () use ($job) {
            FitAssessment::create(['job_posting_id' => $job->id, 'profile_version' => 'x', 'advert_hash' => $job->advertHash(), 'prompt_version' => 1, 'rules' => [], 'assessed_at' => now(), 'score' => 80]);
            $application = new Application(['job_posting_id' => $job->id, 'language' => 'pt', 'job_title' => $job->title, 'job_company' => $job->company, 'job_description' => $job->description]);
            $application->forceFill(['state' => 'draft'])->save();

            return $application;
        });

        $this->pages = [$this->page(1, $this->offer(2))];
        $this->import();

        $this->assertDatabaseHas('applications', ['id' => $application->id, 'job_posting_id' => $job->id, 'job_title' => 'Programadora']);
        $this->actingAs($this->user)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
            ->where('job.closed_at', '2027-01-15T12:00:00.000000Z')->where('applicationId', $application->id)->where('fit.score', 80));
        $this->actingAs($this->admin)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page
            ->where('applicationId', null)->where('fit', null));

        // An account takes its own records with it, and never a shared job.
        $this->deleteAccount($this->user);
        $this->assertDatabaseCount('fit_assessments', 0);
        $this->assertDatabaseCount('job_postings', 2);
    }

    public function test_nobody_is_given_a_shared_job(): void
    {
        $this->expectException(LogicException::class);
        $this->feed()->jobs()->make(['source' => 'itjobs', 'title' => 'T', 'company' => 'E', 'description' => 'D'])
            ->forceFill(['user_id' => $this->user->id])->save();
    }

    public function test_the_administrator_sees_the_last_run_and_asks_for_another(): void
    {
        $this->pages = [$this->page(2, $this->offer(1), $this->offer(2))];
        $this->import();

        $this->actingAs($this->admin)->get(route('admin.settings.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('itJobs.enabled', true)
            ->where('itJobs.open_jobs', 2)
            ->where('itJobs.counts.created', 2)
            ->where('itJobs.problem', null)
            ->where('itJobs.due', false)
            ->where('itJobs.finished_at', '2027-01-15T12:00:00.000000Z')
            ->where('itJobs.last_change.by', $this->admin->name)
            ->missing('itJobs.key'));

        $this->post(route('admin.settings.itjobs.run'))->assertRedirect(route('admin.settings.edit'));
        $this->assertTrue($this->feed()->isDue());

        $this->put(route('admin.settings.itjobs'), ['enabled' => false])->assertRedirect();
        $this->assertFalse($this->feed()->isOn());
        $this->post(route('admin.settings.itjobs.run'));
        $this->assertFalse($this->feed()->isDue());
        $this->put(route('admin.settings.itjobs'), ['enabled' => 'talvez'])->assertSessionHasErrors('enabled');

        config(['services.itjobs.key' => null]);
        $this->put(route('admin.settings.itjobs'), ['enabled' => true]);
        $this->assertFalse($this->feed()->isOn());
    }

    public function test_only_an_administrator_controls_the_import(): void
    {
        foreach ([fn () => auth()->logout(), fn () => $this->actingAs($this->user)] as $become) {
            $become();
            $this->put(route('admin.settings.itjobs'), ['enabled' => false])->assertNotFound();
            $this->post(route('admin.settings.itjobs.run'))->assertNotFound();
        }

        $this->assertTrue($this->feed()->isOn());
    }

    private function feed(): JobFeed
    {
        return JobFeed::of(JobSource::ItJobs);
    }

    private function job(int $externalId): JobPosting
    {
        return $this->feed()->jobs()->where('external_id', (string) $externalId)->sole();
    }

    private function import(): void
    {
        $this->feed()->ask();
        $this->assertTrue(app(ImportJobFeed::class)->handle($this->feed()));
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function assertRun(?JobFeedProblem $problem, array $counts, bool $partial = false): void
    {
        $feed = $this->feed();
        $partial ? $this->assertNotNull($feed->problem) : $this->assertSame($problem, $feed->problem);
        $this->assertSame([...['read' => 0, 'created' => 0, 'updated' => 0, 'closed' => 0, 'skipped' => 0], ...$counts], $feed->counts);
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertListed(User $user, array $ids, int $archived): void
    {
        $this->actingAs($user)->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('archivedCount', $archived)
            ->where('jobs', fn ($jobs) => collect($jobs)->pluck('id')->all() === $ids));
    }

    private function asUser(User $user, Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }

    private function answer(int $page): mixed
    {
        $answer = $this->pages[$page - 1] ?? $this->fail("Page {$page} was not expected.");
        $answer = $answer instanceof Closure ? $answer() : $answer;

        return $answer instanceof ConnectionException ? throw $answer : $answer;
    }

    /**
     * @param  array<string, mixed>  ...$offers
     */
    private function page(int $total, array ...$offers): mixed
    {
        return Http::response(['total' => $total, 'page' => 1, 'limit' => 100, 'results' => $offers]);
    }

    /**
     * As in the documentation of the API, with synthetic values.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function offer(int $id, array $data = []): array
    {
        return [
            'id' => $id,
            'company' => ['id' => 9, 'name' => 'Empresa Exemplo', 'email' => 'rh@example.com', 'phone' => '210000000', 'slug' => 'empresa-exemplo'],
            'companyId' => 9,
            'title' => 'Programadora',
            'body' => '<p>Trabalho em Laravel.</p>',
            'ref' => '',
            'types' => [['id' => '1', 'name' => 'Full-time']],
            'locations' => [['id' => '14', 'name' => 'Lisboa']],
            'publishedAt' => '2027-01-10 10:00:00',
            'updatedAt' => '2027-01-10 10:00:00',
            'slug' => 'programadora',
            ...$data,
        ];
    }
}
