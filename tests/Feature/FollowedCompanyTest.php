<?php

namespace Tests\Feature;

use App\Actions\FollowCompany;
use App\Actions\ImportJobFeed;
use App\Enums\JobFeedProblem;
use App\Enums\JobSource;
use App\Models\Application;
use App\Models\FollowedCompany;
use App\Models\JobFeed;
use App\Models\JobPosting;
use App\Models\User;
use App\Support\CompanyLink;
use App\Support\CurrentUser;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FollowedCompanyTest extends TestCase
{
    use RefreshDatabase;

    private const string GREENHOUSE = 'https://boards-api.greenhouse.io/v1/boards/exemplo';

    private const string LEVER = 'https://api.lever.co/v0/postings/empresa-exemplo';

    private const string ASHBY = 'https://api.ashbyhq.com/posting-api/job-board/Exemplo%20Lda';

    private User $user;

    private User $other;

    /** @var array<string, mixed> What each address answers, without its query. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $answer = $this->answers[strtok($request->url(), '?')] ?? Http::response(['error' => 'Not found'], 404);
            $answer = $answer instanceof Closure ? $answer($request) : $answer;

            return $answer instanceof ConnectionException ? throw $answer : $answer;
        });
        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->greenhouse($this->greenhouseJob(1, 'Lisbon, Portugal'));
        $this->lever($this->leverJob('a', 'Lisbon'));
        $this->ashby($this->ashbyJob(1));
    }

    public function test_greenhouse_jobs_in_portugal_and_remote_ones_are_imported(): void
    {
        $this->greenhouse(
            $this->greenhouseJob(1, 'Lisbon (Hybrid)', ['content' => '&lt;p&gt;Ol&amp;aacute;&lt;/p&gt;&lt;ul&gt;&lt;li&gt;PHP&lt;/li&gt;&lt;/ul&gt;', 'language' => 'pt-PT']),
            $this->greenhouseJob(2, 'Remote - US', ['absolute_url' => 'javascript:alert(1)']),
            $this->greenhouseJob(3, 'Berlin, Germany'),
            $this->greenhouseJob(4, 'Multiple Locations', ['offices' => [['id' => 1, 'name' => 'Porto', 'location' => null]]]),
        );
        $feed = $this->follow('https://boards.greenhouse.io/exemplo');
        $this->import();

        $this->assertSame(['read' => 3, 'created' => 3, 'updated' => 0, 'closed' => 0, 'skipped' => 0], $feed->refresh()->counts);
        [$hybrid, $remote, $office] = $feed->jobs()->orderBy('external_id')->get();
        $this->assertSame(
            ['greenhouse', '1', 'Programadora', 'Exemplo, Lda.', 'Lisboa', 'PT', 'hybrid', 'pt', "Olá\n\n• PHP", 'https://boards.greenhouse.io/exemplo/jobs/1', null],
            [$hybrid->source->value, $hybrid->external_id, $hybrid->title, $hybrid->company, $hybrid->location, $hybrid->country, $hybrid->work_mode?->value, $hybrid->language, $hybrid->description, $hybrid->url, $hybrid->user_id],
        );
        // The limit of a remote job stays.
        $this->assertSame(['US', 'remote', 'https://boards.greenhouse.io/exemplo/jobs/2'], [$remote->country, $remote->work_mode?->value, $remote->url]);
        $this->assertSame('Porto', $office->location);
    }

    public function test_lever_jobs_are_imported_with_every_part_of_the_advert(): void
    {
        $this->lever(
            $this->leverJob('a', 'Lisbon', [
                'country' => 'PT', 'workplaceType' => 'hybrid', 'createdAt' => 1799928000000,
                'categories' => ['location' => 'Lisbon', 'commitment' => 'Full-time', 'allLocations' => ['Lisbon', 'Porto']],
                'lists' => [['text' => 'Requisitos', 'content' => '<li>PHP</li><li>Inglês</li>']],
                'additional' => '<div>Até breve</div>',
                'salaryRange' => ['currency' => 'EUR', 'interval' => 'per-year-salary', 'min' => 30000, 'max' => 42000],
            ]),
            $this->leverJob('b', 'Europe', ['workplaceType' => 'remote', 'categories' => ['location' => 'Europe', 'commitment' => 'Intern']]),
            $this->leverJob('c', 'Madrid', ['country' => 'ES', 'workplaceType' => 'on-site']),
        );
        $feed = $this->follow('https://jobs.lever.co/empresa-exemplo');
        $this->import();

        [$hybrid, $remote] = $feed->jobs()->orderBy('external_id')->get();
        $this->assertSame(2, $feed->jobs()->count());
        $this->assertSame(
            ['Empresa Exemplo', 'Lisboa / Porto', 'PT', 'hybrid', 'full_time', '30000.00', '42000.00', 'year', "Trabalho em Laravel.\n\nRequisitos\n\n• PHP\n• Inglês\n\nAté breve", '2027-01-14 12:00:00'],
            [$hybrid->company, $hybrid->location, $hybrid->country, $hybrid->work_mode?->value, $hybrid->contract_type?->value, $hybrid->salary_min, $hybrid->salary_max, $hybrid->salary_period?->value, $hybrid->description, $hybrid->getRawOriginal('published_at')],
        );
        $this->assertSame(['Europe', null, 'remote', 'internship'], [$remote->location, $remote->country, $remote->work_mode?->value, $remote->contract_type?->value]);
    }

    public function test_a_long_lever_list_is_read_in_pages_that_overlap(): void
    {
        $all = array_map(fn (int $id) => $this->leverJob("j{$id}", 'Lisbon'), range(1, 150));
        $this->answers[self::LEVER] = fn (Request $request) => Http::response(array_slice($all, (int) $request['skip'], 100));
        $feed = $this->follow('https://jobs.lever.co/empresa-exemplo');
        $this->import();
        $this->assertNull($feed->refresh()->problem);
        $this->assertSame(150, $feed->jobs()->whereNull('closed_at')->count());

        // One on the first page disappears before the second is read.
        $this->answers[self::LEVER] = fn (Request $request) => Http::response(array_slice((int) $request['skip'] === 0 ? $all : array_slice($all, 1), (int) $request['skip'], 100));
        $this->import($feed);
        $this->assertSame(JobFeedProblem::Changed, $feed->refresh()->problem);
        $this->assertSame(0, $feed->jobs()->whereNotNull('closed_at')->count());
    }

    public function test_the_european_lever_has_its_own_address(): void
    {
        $this->answers['https://api.eu.lever.co/v0/postings/empresa-exemplo'] = Http::response([]);
        $feed = $this->follow('https://jobs.eu.lever.co/empresa-exemplo');

        $this->assertSame(['Empresa Exemplo', 'https://jobs.eu.lever.co/empresa-exemplo'], [$feed->name, $feed->address()]);
        $this->assertFalse($feed->is($this->follow('https://jobs.lever.co/empresa-exemplo')));
    }

    public function test_ashby_jobs_are_imported_without_the_hidden_ones(): void
    {
        $this->ashby(
            $this->ashbyJob(1, [
                'workplaceType' => 'Remote', 'isRemote' => true, 'location' => 'Spain', 'employmentType' => 'Contract',
                'compensation' => ['summaryComponents' => [
                    ['compensationType' => 'Salary', 'interval' => '1 HOUR', 'currencyCode' => 'EUR', 'minValue' => 40, 'maxValue' => 55],
                    ['compensationType' => 'Bonus', 'interval' => '1 YEAR', 'currencyCode' => 'EUR', 'minValue' => 1, 'maxValue' => 2],
                ]],
            ]),
            $this->ashbyJob(2, ['location' => 'Madrid', 'address' => ['postalAddress' => ['addressCountry' => 'Spain']], 'isRemote' => true, 'workplaceType' => 'Hybrid',
                'secondaryLocations' => [['location' => 'HQ', 'address' => ['addressLocality' => 'Lisboa', 'addressCountry' => 'Portugal']]]]),
            $this->ashbyJob(3, ['isListed' => false]),
            $this->ashbyJob(4, ['location' => 'Paris', 'workplaceType' => 'Hybrid', 'isRemote' => true]),
        );
        $feed = $this->follow('https://jobs.ashbyhq.com/Exemplo%20Lda');
        $this->import();

        [$remote, $hybrid] = $feed->jobs()->orderBy('external_id')->get();
        $this->assertSame(2, $feed->jobs()->count());
        $this->assertSame(
            ['Exemplo Lda', null, 'ES', 'remote', 'contractor', '40.00', 'hour', '2027-01-10 10:00:00'],
            [$remote->company, $remote->location, $remote->country, $remote->work_mode?->value, $remote->contract_type?->value, $remote->salary_min, $remote->salary_period?->value, $remote->getRawOriginal('published_at')],
        );
        $this->assertSame(['Madrid / HQ', null, 'hybrid'], [$hybrid->location, $hybrid->country, $hybrid->work_mode?->value]);
    }

    public function test_a_company_is_shown_before_it_is_followed(): void
    {
        $this->greenhouse($this->greenhouseJob(1, 'Porto'), $this->greenhouseJob(2, 'Berlin, Germany'));

        $this->actingAs($this->user)->postJson(route('companies.look'), ['url' => 'job-boards.greenhouse.io/exemplo/jobs/2'])
            ->assertOk()->assertExactJson(['status' => 'found', 'company' => ['name' => 'Exemplo, Lda.', 'total' => 2, 'wanted' => 1, 'source' => 'greenhouse']]);
        $this->assertDatabaseCount('job_feeds', 0);
        $this->assertDatabaseCount('followed_companies', 0);

        // Following it right after asks for nothing again.
        $this->post(route('companies.store'), ['url' => 'https://boards.greenhouse.io/Exemplo'])->assertRedirect(route('companies.index'));
        Http::assertSentCount(2);
        $this->get(route('companies.index'))->assertInertia(fn (Assert $page) => $page
            ->component('jobs/Companies')->has('companies', 1)
            ->where('companies.0.name', 'Exemplo, Lda.')->where('companies.0.source', 'greenhouse')
            ->where('companies.0.url', 'https://boards.greenhouse.io/Exemplo')->where('companies.0.importing', true));
    }

    public function test_an_address_that_is_not_of_a_company_is_refused_and_never_opened(): void
    {
        $this->actingAs($this->user);

        foreach (['https://exemplo.example/vagas', 'https://boards.greenhouse.io.exemplo.example/exemplo', 'http://127.0.0.1/', ''] as $url) {
            $this->postJson(route('companies.look'), ['url' => $url])->assertJsonValidationErrors('url');
            $this->post(route('companies.store'), ['url' => $url])->assertSessionHasErrors('url');
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('job_feeds', 0);
    }

    public function test_a_page_that_does_not_exist_or_does_not_answer_is_not_followed(): void
    {
        $this->actingAs($this->user);
        $this->answers['https://api.lever.co/v0/postings/fora'] = new ConnectionException('x');
        $this->answers['https://api.lever.co/v0/postings/estranho'] = Http::response('<html>');

        foreach (['nada' => 'not_found', 'fora' => 'unreachable', 'estranho' => 'unreadable'] as $board => $problem) {
            $this->postJson(route('companies.look'), ['url' => "https://jobs.lever.co/{$board}"])
                ->assertExactJson(['status' => 'failed', 'message' => __("companies.problem.{$problem}")]);
            $this->post(route('companies.store'), ['url' => "https://jobs.lever.co/{$board}"])->assertSessionHasErrors('url');
        }

        $this->assertDatabaseCount('job_feeds', 0);
    }

    public function test_a_company_followed_by_two_people_is_imported_once(): void
    {
        $feed = $this->follow('https://boards.greenhouse.io/exemplo');
        $this->assertTrue($feed->is($this->follow('https://job-boards.greenhouse.io/EXEMPLO', $this->other)));
        $this->follow('https://boards.greenhouse.io/exemplo');
        $this->assertDatabaseCount('followed_companies', 2);

        $sent = count(Http::recorded());
        $this->import();
        $this->import();
        $this->assertCount($sent + 1, Http::recorded());
        $this->assertDatabaseCount('job_postings', 1);
        $id = $feed->jobs()->sole()->id;
        $this->assertListed($this->user, [$id]);
        $this->assertListed($this->other, [$id]);

        // It goes on while one of them follows it.
        $this->unfollow($this->user);
        $this->travel(7)->hours();
        $this->import();
        $this->assertCount($sent + 2, Http::recorded());
        $this->unfollow($this->other);
        $this->travel(7)->hours();
        $this->import();
        $this->assertCount($sent + 2, Http::recorded());

        // Following again brings it up to date.
        $this->follow('https://boards.greenhouse.io/exemplo');
        $this->assertTrue($feed->refresh()->isDue());
    }

    public function test_only_who_follows_a_company_has_its_jobs_and_those_with_an_application_stay(): void
    {
        $this->greenhouse($this->greenhouseJob(1, 'Lisbon'), $this->greenhouseJob(2, 'Porto'));
        $feed = $this->follow('https://boards.greenhouse.io/exemplo');
        $this->import();
        [$applied, $archived] = $feed->jobs()->orderBy('external_id')->get();
        $this->assertListed($this->other, []);
        $this->asUser($this->user, function () use ($applied): void {
            (new Application(['job_posting_id' => $applied->id, 'language' => 'pt', 'job_title' => 'T', 'job_company' => 'E', 'job_description' => 'D']))
                ->forceFill(['state' => 'draft'])->save();
        });
        $this->actingAs($this->user)->patch(route('jobs.archive', $archived));
        $this->assertListed($this->user, [$applied->id], archived: 1);

        $this->unfollow($this->user);

        $this->assertListed($this->user, [$applied->id]);
        $this->assertDatabaseCount('job_postings', 2);
        $this->get(route('jobs.show', $applied))->assertOk();
    }

    public function test_a_link_to_a_job_outside_the_list_can_still_be_added(): void
    {
        $feed = $this->follow('https://boards.greenhouse.io/exemplo');
        $this->import();
        $shared = $feed->jobs()->sole();
        $form = ['title' => 'Minha', 'company' => 'E', 'description' => 'D', 'url' => $shared->url];

        $this->actingAs($this->user)->post(route('jobs.store'), $form)->assertRedirect(route('jobs.show', $shared));
        $this->actingAs($this->other)->post(route('jobs.store'), $form);
        $own = JobPosting::query()->withoutGlobalScopes()->where('user_id', $this->other->id)->sole();
        $this->assertListed($this->other, [$own->id]);
    }

    public function test_a_page_that_is_gone_is_a_problem_of_that_company_only(): void
    {
        $gone = $this->follow('https://boards.greenhouse.io/exemplo');
        $fine = $this->follow('https://jobs.lever.co/empresa-exemplo');
        $this->import();

        unset($this->answers[self::GREENHOUSE.'/jobs']);
        $this->lever($this->leverJob('a', 'Lisbon'), $this->leverJob('b', 'Porto'));
        $this->travel(7)->hours();
        $this->import();

        $this->assertSame(JobFeedProblem::NotFound, $gone->refresh()->problem);
        $this->assertSame(1, $gone->jobs()->whereNull('closed_at')->count());
        $this->assertNull($fine->refresh()->problem);
        $this->assertSame(2, $fine->jobs()->count());
        $this->actingAs($this->user)->get(route('companies.index'))->assertInertia(fn (Assert $page) => $page
            ->where('companies.0.name', 'Empresa Exemplo')->where('companies.0.problem', null)
            ->where('companies.1.name', 'Exemplo, Lda.')->where('companies.1.problem', 'not_found')->where('companies.1.importing', false));
    }

    public function test_a_list_that_was_cut_or_is_not_as_expected_closes_nothing(): void
    {
        $feeds = [$this->follow('https://boards.greenhouse.io/exemplo'), $this->follow('https://jobs.lever.co/empresa-exemplo'), $this->follow('https://jobs.ashbyhq.com/Exemplo%20Lda')];
        $this->import();

        $this->answers[self::GREENHOUSE.'/jobs'] = Http::response(['jobs' => [], 'meta' => ['total' => 1]]);
        $this->answers[self::LEVER] = Http::response([['text' => 'x']]);
        $this->answers[self::ASHBY] = Http::response(['jobs' => [['title' => 'x', 'jobUrl' => 'https://jobs.ashbyhq.com/x']]]);
        $this->travel(7)->hours();
        $this->import();

        $this->assertSame(['changed', 'unreadable', 'unreadable'], array_map(fn (JobFeed $feed) => $feed->refresh()->problem?->value, $feeds));
        $this->assertSame(0, JobPosting::query()->withoutGlobalScopes()->whereNotNull('closed_at')->count());

        // Really empty, without a problem.
        $this->greenhouse();
        $this->lever();
        $this->ashby();
        $this->travel(7)->hours();
        $this->import();
        $this->assertSame([null, null, null], array_map(fn (JobFeed $feed) => $feed->refresh()->problem, $feeds));
        $this->assertSame(3, JobPosting::query()->withoutGlobalScopes()->whereNotNull('closed_at')->count());
    }

    public function test_nobody_sees_or_ends_what_another_person_follows(): void
    {
        $this->follow('https://boards.greenhouse.io/exemplo');
        $id = $this->asUser($this->user, fn () => FollowedCompany::query()->sole()->id);

        $this->actingAs($this->other)->get(route('companies.index'))->assertInertia(fn (Assert $page) => $page->has('companies', 0));
        $this->delete(route('companies.destroy', $id))->assertNotFound();
        $this->assertDatabaseCount('followed_companies', 1);

        auth()->logout();
        $this->get(route('companies.index'))->assertRedirect(route('login'));
        $this->postJson(route('companies.look'), ['url' => 'https://jobs.lever.co/empresa-exemplo'])->assertUnauthorized();

        // An account takes what it follows with it, and leaves the jobs.
        $this->deleteAccount($this->user);
        $this->assertDatabaseCount('followed_companies', 0);
        $this->assertDatabaseCount('job_feeds', 1);
    }

    public function test_there_is_a_limit_of_companies(): void
    {
        $this->asUser($this->user, function (): void {
            foreach (range(1, FollowCompany::MAX) as $number) {
                $feed = JobFeed::create(['source' => JobSource::Lever, 'board' => "e{$number}", 'board_key' => "e{$number}", 'name' => 'E']);
                FollowedCompany::create(['job_feed_id' => $feed->id]);
            }
        });

        $this->actingAs($this->user)->post(route('companies.store'), ['url' => 'https://jobs.lever.co/empresa-exemplo'])->assertSessionHasErrors('url');
        Http::assertNothingSent();
    }

    private function follow(string $address, ?User $user = null): JobFeed
    {
        $link = CompanyLink::parse($address) ?? $this->fail($address);

        return $this->asUser($user ?? $this->user, function () use ($link): JobFeed {
            $company = app(FollowCompany::class)->handle($link);

            return $company instanceof FollowedCompany ? $company->feed : $this->fail($company->value);
        });
    }

    private function unfollow(User $user): void
    {
        $id = $this->asUser($user, fn () => FollowedCompany::query()->sole()->id);
        $this->actingAs($user)->delete(route('companies.destroy', $id))->assertRedirect(route('companies.index'));
    }

    private function import(?JobFeed $feed = null): void
    {
        if ($feed !== null) {
            $feed->ask();
            app(ImportJobFeed::class)->handle($feed);

            return;
        }

        Artisan::call('jobs:import');
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertListed(User $user, array $ids, int $archived = 0): void
    {
        $this->actingAs($user)->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('archivedCount', $archived)
            ->where('jobs', fn ($jobs) => collect($jobs)->pluck('id')->all() === $ids));
    }

    private function asUser(User $user, Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }

    /**
     * @param  array<string, mixed>  ...$jobs
     */
    private function greenhouse(array ...$jobs): void
    {
        $this->answers[self::GREENHOUSE] = Http::response(['name' => 'Exemplo, Lda.', 'content' => '']);
        $this->answers['https://boards-api.greenhouse.io/v1/boards/Exemplo'] = $this->answers[self::GREENHOUSE];
        $this->answers['https://boards-api.greenhouse.io/v1/boards/EXEMPLO'] = $this->answers[self::GREENHOUSE];
        $this->answers[self::GREENHOUSE.'/jobs'] = Http::response(['jobs' => $jobs, 'meta' => ['total' => count($jobs)]]);
    }

    /**
     * @param  array<string, mixed>  ...$jobs
     */
    private function lever(array ...$jobs): void
    {
        $this->answers[self::LEVER] = fn (Request $request) => Http::response(array_slice($jobs, (int) $request['skip'], (int) $request['limit']));
    }

    /**
     * @param  array<string, mixed>  ...$jobs
     */
    private function ashby(array ...$jobs): void
    {
        $this->answers[self::ASHBY] = Http::response(['apiVersion' => '1', 'jobs' => $jobs]);
    }

    /**
     * As in the documentation, with synthetic values.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function greenhouseJob(int $id, string $location, array $data = []): array
    {
        return [
            'id' => $id, 'internal_job_id' => $id + 100, 'title' => 'Programadora', 'updated_at' => '2027-01-10T10:00:00-05:00', 'requisition_id' => 'R1',
            'location' => ['name' => $location], 'absolute_url' => "https://boards.greenhouse.io/exemplo/jobs/{$id}", 'language' => 'en', 'metadata' => null,
            'content' => '&lt;p&gt;Trabalho em Laravel.&lt;/p&gt;', 'departments' => [], 'offices' => [], ...$data,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function leverJob(string $id, string $location, array $data = []): array
    {
        return [
            'id' => $id, 'text' => 'Programadora', 'categories' => ['location' => $location, 'commitment' => 'Permanente', 'team' => 'Produto', 'allLocations' => [$location]],
            'country' => null, 'description' => '<div>Trabalho em Laravel.</div>', 'descriptionPlain' => 'Trabalho em Laravel.', 'lists' => [], 'additional' => '',
            'hostedUrl' => "https://jobs.lever.co/empresa-exemplo/{$id}", 'applyUrl' => "https://jobs.lever.co/empresa-exemplo/{$id}/apply", 'workplaceType' => 'unspecified', ...$data,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ashbyJob(int $id, array $data = []): array
    {
        $uuid = sprintf('00000000-0000-4000-8000-%012d', $id);

        return [
            'title' => 'Programadora', 'location' => 'Lisboa', 'secondaryLocations' => [], 'department' => 'Produto', 'team' => 'Produto', 'isListed' => true, 'isRemote' => false,
            'workplaceType' => 'OnSite', 'descriptionHtml' => '<p>Trabalho em Laravel.</p>', 'descriptionPlain' => 'Trabalho em Laravel.', 'publishedAt' => '2027-01-10T10:00:00.000+00:00',
            'employmentType' => 'FullTime', 'jobUrl' => "https://jobs.ashbyhq.com/Exemplo%20Lda/{$uuid}", 'applyUrl' => "https://jobs.ashbyhq.com/Exemplo%20Lda/{$uuid}/application", ...$data,
        ];
    }
}
