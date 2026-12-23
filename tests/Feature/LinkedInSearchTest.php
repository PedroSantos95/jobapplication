<?php

namespace Tests\Feature;

use App\Actions\SaveJobPosting;
use App\Enums\HelperCapability;
use App\Enums\JobSource;
use App\Enums\LinkedInUse;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\HelperTaskTypes;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\JobPosting;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSearch;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\ProbeTask;
use Tests\TestCase;

class LinkedInSearchTest extends TestCase
{
    use RefreshDatabase;

    private const array SEARCH = ['keywords' => 'laravel', 'location' => 'Lisboa', 'remote' => true, 'posted_within' => 'week'];

    private const array JOB = [
        'title' => 'Programadora &amp; Formadora',
        'hiringOrganization' => 'Exemplo Lda',
        'jobLocation' => [['address' => ['addressLocality' => 'Lisboa', 'addressRegion' => null, 'addressCountry' => 'PT']]],
        'jobLocationType' => 'TELECOMMUTE',
        'employmentType' => ['FULL_TIME'],
        'description' => '&lt;p&gt;Texto do anúncio.&lt;/p&gt;&lt;ul&gt;&lt;li&gt;PHP&lt;/li&gt;&lt;/ul&gt;',
        'datePosted' => '2027-01-12T09:30:00.000Z',
        'validThrough' => null,
    ];

    private User $user;

    private User $other;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        app(LinkedInIntegration::class)->turnOn($this->user);
        $this->token = $this->link($this->user);
    }

    public function test_a_search_is_saved_and_run_with_a_button(): void
    {
        $this->actingAs($this->user)->post(route('linkedin-searches.store'), self::SEARCH)
            ->assertRedirect(route('linkedin-searches.index'))->assertSessionHasNoErrors();
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('linkedin/Searches')
            ->where('searches.0', fn ($search) => collect($search)->except('id')->all() === [
                ...self::SEARCH, 'ran_at' => null, 'has_more' => false,
                'counts' => ['created' => 0, 'updated' => 0, 'skipped' => 0], 'task' => null,
            ])
            ->where('limit', ['per_day' => 10, 'used' => 0])
            ->where('has_helper', true));
        $this->assertDatabaseCount('helper_tasks', 0);

        $search = $this->search();
        $this->post(route('linkedin-searches.run', $search))->assertRedirect(route('linkedin-searches.index'));
        // It already waits, so a second click changes nothing.
        $this->post(route('linkedin-searches.run', $search));
        $this->assertDatabaseCount('helper_tasks', 1);

        $this->next()->assertJsonPath('task.type', 'linkedin_search')
            ->assertJsonPath('task.input', [...self::SEARCH, 'max_pages' => 3, 'max_jobs' => 25]);
        $this->post(route('linkedin-searches.run', $search));
        $this->assertDatabaseCount('helper_tasks', 1);
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('searches.0.task', ['state' => 'running', 'error_code' => null])
            ->where('searches.0.ran_at', now()->toJSON())
            ->where('limit.used', 1));
    }

    public function test_only_the_keywords_are_required(): void
    {
        $this->actingAs($this->user);
        $this->post(route('linkedin-searches.store'), ['keywords' => 'vue', 'location' => '', 'remote' => false, 'posted_within' => null])
            ->assertSessionHasNoErrors();
        $this->runSearch($this->search());
        $this->next()->assertJsonPath('task.input.location', null)->assertJsonPath('task.input.posted_within', null);

        foreach (['keywords' => '', 'location' => str_repeat('a', 101), 'remote' => 'talvez', 'posted_within' => 'year'] as $field => $value) {
            $this->actingAs($this->user)->post(route('linkedin-searches.store'), [...self::SEARCH, $field => $value])->assertSessionHasErrors($field);
        }
    }

    public function test_a_found_job_is_saved_with_what_the_page_shows(): void
    {
        $id = $this->start();
        $this->part($id, '4100000001')->assertOk()->assertExactJson(['state' => 'running', 'error_code' => null]);

        $job = $this->job('4100000001');
        $this->assertSame([
            'source' => 'linkedin', 'url' => 'https://www.linkedin.com/jobs/view/4100000001', 'title' => 'Programadora & Formadora',
            'company' => 'Exemplo Lda', 'location' => 'Lisboa', 'country' => 'PT', 'work_mode' => 'remote', 'contract_type' => 'full_time',
            'description' => "Texto do anúncio.\n\n• PHP", 'published_at' => '2027-01-12T09:30:00.000000Z', 'easy_apply' => true,
        ], array_intersect_key($job->toArray(), array_flip([
            'source', 'url', 'title', 'company', 'location', 'country', 'work_mode', 'contract_type', 'description', 'easy_apply', 'published_at',
        ])));
        $this->assertSame($this->user->id, $job->user_id);

        $this->actingAs($this->user)->get(route('jobs.show', $job))->assertInertia(fn (Assert $page) => $page->where('job.easy_apply', true));
        $this->actingAs($this->other)->get(route('jobs.show', $job))->assertNotFound();
    }

    public function test_the_same_search_again_updates_and_keeps_the_archive(): void
    {
        $id = $this->start();
        $this->part($id, '1');
        $this->part($id, '2');
        $this->part($id, '3', null);
        $this->finish($id, more: true);
        $this->assertFound(2, 0, 1, true);

        $archived = $this->job('2');
        $this->actingAs($this->user)->patch(route('jobs.archive', $archived));
        $this->travel(2)->hours();

        $id = $this->start();
        // A new run starts its own count.
        $this->assertFound(0, 0, 0);
        $this->part($id, '1', ['title' => 'Programadora sénior', 'jobLocation' => [], 'datePosted' => null], easyApply: null);
        $this->part($id, '2', ['description' => 'Texto novo.']);
        $this->part($id, '4');
        $this->finish($id);
        $this->assertFound(1, 2, 0);

        $this->assertDatabaseCount('job_postings', 3);
        $updated = $this->job('1');
        $this->assertSame('Programadora sénior', $updated->title);
        // What the page no longer says stays.
        $this->assertSame(['Lisboa', 'PT', true], [$updated->location, $updated->country, $updated->easy_apply]);
        $this->assertSame('2027-01-12', $updated->published_at?->toDateString());
        $this->assertSame('Texto novo.', $this->job('2')->description);
        $this->assertSame($archived->refresh()->archived_at?->toJSON(), $this->job('2')->archived_at?->toJSON());
        $this->assertNotNull($this->job('2')->archived_at);
    }

    public function test_a_job_added_by_link_is_the_same_job(): void
    {
        $byHand = $this->as($this->user, fn () => app(SaveJobPosting::class)->handle(JobSource::LinkedIn, [
            'title' => 'Escrita à mão', 'company' => 'Exemplo', 'description' => 'Colado.', 'url' => 'https://pt.linkedin.com/jobs/view/x-at-y-77/?trk=a',
        ]));

        $this->part($this->start(), '77');

        $job = $this->job('77');
        $this->assertSame($byHand->id, $job->id);
        $this->assertSame('Programadora & Formadora', $job->title);
        // The link stays as the person gave it.
        $this->assertSame($byHand->url, $job->url);
        $this->assertFound(0, 1, 0);
    }

    public function test_a_place_without_a_country_does_not_keep_the_old_one(): void
    {
        $id = $this->start();
        $this->part($id, '1');
        $this->part($id, '1', ['jobLocation' => ['Madrid, Espanha']]);

        $this->assertSame(['Madrid, Espanha', null], [$this->job('1')->location, $this->job('1')->country]);
    }

    public function test_a_run_that_starts_over_counts_each_job_once(): void
    {
        $id = $this->start();
        $this->part($id, '1');
        $this->part($id, '1');
        $this->part($id, '2', null);
        $this->callApi("tasks/{$id}/stop", ['state' => 'queued', 'error_code' => 'browser_error'])->assertOk();
        $this->assertFound(1, 0, 1);

        $this->travel(61)->seconds();
        $this->next()->assertJsonPath('task.id', $id);
        foreach (['1', '2', '3'] as $job) {
            $this->part($id, $job, attempt: 2)->assertOk();
        }
        $this->callApi("tasks/{$id}/result", ['attempt' => 2, 'result' => ['more' => false]])->assertOk();

        $this->assertFound(3, 0, 0);
        $this->assertSame(2, $this->as($this->user, fn () => LinkedInAccount::current()->usedToday(LinkedInUse::Search)));
    }

    public function test_a_run_cut_short_keeps_what_it_found_and_says_why(): void
    {
        $id = $this->start();
        $this->part($id, '1');
        $this->callApi('linkedin/report', ['event' => 'captcha'])->assertOk();
        $this->callApi("tasks/{$id}/stop", ['state' => 'waiting_for_user', 'error_code' => 'linkedin_captcha'])->assertOk();

        $this->assertFound(1, 0, 0);
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('linkedInPaused', true)
            ->where('searches.0.task', ['state' => 'waiting_for_user', 'error_code' => 'linkedin_captcha']));

        // Asking again replaces the one that waits.
        $this->runSearch($this->search());
        $this->assertSame('cancelled', $this->task($id)->state->value);
        $this->assertNotSame($id, $this->search()->helper_task_id);
        $this->next()->assertExactJson(['task' => null]);
    }

    public function test_the_switch_stops_a_running_search_and_keeps_what_it_found(): void
    {
        $id = $this->start();
        $this->part($id, '1')->assertOk();
        app(LinkedInIntegration::class)->turnOff($this->user);

        $this->part($id, '2')->assertConflict()->assertExactJson(['state' => 'cancelled', 'error_code' => 'not_allowed']);
        $this->assertSame(['1'], $this->as($this->user, fn () => JobPosting::query()->pluck('external_id')->all()));

        $this->page()->assertNotFound();
        $this->post(route('linkedin-searches.store'), self::SEARCH)->assertNotFound();
        $this->post(route('linkedin-searches.run', $this->search()))->assertNotFound();
        $this->delete(route('linkedin-searches.destroy', $this->search()))->assertNotFound();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function wrongParts(): array
    {
        $job = self::JOB;

        return [
            'nothing' => [null],
            'a text' => ['x'],
            'an address as ID' => [['id' => '1/../../feed', 'easy_apply' => null, 'job' => $job]],
            'no title' => [['id' => '1', 'easy_apply' => null, 'job' => array_diff_key($job, ['title' => 0])]],
            'a recruiter' => [['id' => '1', 'easy_apply' => null, 'job' => [...$job, 'recruiter' => 'Rita']]],
            'an employee' => [['id' => '1', 'easy_apply' => null, 'job' => [...$job, 'hiringOrganization' => ['name' => 'X', 'employee' => 'Rita']]]],
        ];
    }

    #[DataProvider('wrongParts')]
    public function test_a_part_that_does_not_fit_fails_the_task_and_saves_nothing(mixed $part): void
    {
        $id = $this->start();

        $this->callApi("tasks/{$id}/part", ['part' => $part])->assertUnprocessable()
            ->assertExactJson(['state' => 'failed', 'error_code' => 'invalid_result']);
        $this->assertDatabaseCount('job_postings', 0);
    }

    public function test_a_part_without_a_usable_text_is_skipped(): void
    {
        $id = $this->start();
        $this->part($id, '1', ['description' => '<p> </p>'])->assertOk();

        $this->assertFound(0, 0, 1);
        $this->assertDatabaseCount('job_postings', 0);
    }

    public function test_only_the_helper_with_the_task_sends_parts(): void
    {
        $id = $this->start();

        $this->part($id, '1', attempt: 2)->assertConflict();
        $this->part($id, '1', token: $this->link($this->user))->assertConflict();
        $this->part($id, '1', token: $this->link($this->other))->assertNotFound();
        $this->finish($id);
        $this->part($id, '1')->assertConflict();
        $this->assertDatabaseCount('job_postings', 0);
    }

    public function test_a_type_without_parts_refuses_them(): void
    {
        app(HelperTaskTypes::class)->register(new ProbeTask(HelperCapability::Browser));
        $task = $this->as($this->user, fn () => app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']));
        $this->next()->assertJsonPath('task.id', $task->id);

        $this->callApi("tasks/{$task->id}/part", ['part' => ['text' => 'x']])->assertUnprocessable();
    }

    public function test_a_failure_to_save_says_nothing_about_the_job(): void
    {
        Exceptions::fake();
        $id = $this->start();
        JobPosting::creating(fn () => throw new RuntimeException('Programadora na Exemplo Lda'));

        $this->part($id, '1')->assertServerError();

        Exceptions::assertReported(fn (RuntimeException $exception) => ! str_contains((string) $exception, 'Exemplo Lda'));
        $this->assertSame('running', $this->task($id)->state->value);
        $this->assertFound(0, 0, 0);
    }

    public function test_it_counts_towards_the_daily_limit(): void
    {
        $this->as($this->user, fn () => LinkedInAccount::current()->forceFill(['searches_per_day' => 1])->save());
        $this->finish($this->start());
        $this->travel(61)->seconds();
        $this->runSearch($this->search());

        $this->next()->assertExactJson(['task' => null]);
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('limit', ['per_day' => 1, 'used' => 1])
            ->where('searches.0.task.state', 'queued'));
        $this->travel(1)->days();
        $this->next()->assertJsonPath('task.type', 'linkedin_search');
    }

    public function test_deleting_a_search_stops_it_and_keeps_its_jobs(): void
    {
        $id = $this->start();
        $this->part($id, '1');

        $this->actingAs($this->user)->delete(route('linkedin-searches.destroy', $this->search()))->assertRedirect(route('linkedin-searches.index'));

        $this->assertDatabaseCount('linked_in_searches', 0);
        $this->part($id, '2')->assertConflict();
        $this->assertDatabaseCount('job_postings', 1);
    }

    public function test_the_searches_of_another_person_do_not_exist(): void
    {
        $id = $this->start();
        $search = $this->search();

        $this->page($this->other)->assertInertia(fn (Assert $page) => $page->where('searches', []));
        $this->post(route('linkedin-searches.run', $search))->assertNotFound();
        $this->delete(route('linkedin-searches.destroy', $search))->assertNotFound();
        $this->assertSame($id, $this->search()->helper_task_id);

        // Both may have the same job.
        $this->part($id, '1');
        $theirs = $this->as($this->other, fn () => app(SaveJobPosting::class)->import(JobSource::LinkedIn, [
            'title' => 'A mesma', 'company' => 'Exemplo', 'description' => 'Texto.', 'external_id' => '1', 'url' => 'https://www.linkedin.com/jobs/view/1',
        ]));
        $this->assertTrue($theirs->wasRecentlyCreated);
        $this->assertNotSame('A mesma', $this->job('1')->title);
    }

    public function test_guests_go_to_the_login(): void
    {
        auth()->logout();

        $this->get(route('linkedin-searches.index'))->assertRedirect(route('login'));
        $this->post(route('linkedin-searches.store'), self::SEARCH)->assertRedirect(route('login'));
    }

    /** Save the search if there is none, run it and hand it to the helper. */
    private function start(): string
    {
        $search = $this->as($this->user, fn () => LinkedInSearch::query()->first() ?? LinkedInSearch::create(self::SEARCH));
        $this->runSearch($search);

        return $this->next()->assertJsonPath('task.type', 'linkedin_search')->json('task.id');
    }

    private function runSearch(LinkedInSearch $search): void
    {
        $this->actingAs($this->user)->post(route('linkedin-searches.run', $search))->assertRedirect(route('linkedin-searches.index'));
    }

    /**
     * @param  array<string, mixed>|null  $job  What differs from JOB. Null for a job that could not be read
     * @return TestResponse<Response>
     */
    private function part(string $task, string $id, ?array $job = [], ?bool $easyApply = true, int $attempt = 1, ?string $token = null): TestResponse
    {
        return $this->callApi("tasks/{$task}/part", ['attempt' => $attempt, 'part' => [
            'id' => $id,
            'easy_apply' => $job === null ? null : $easyApply,
            'job' => $job === null ? null : [...self::JOB, ...$job],
        ]], $token);
    }

    private function finish(string $task, bool $more = false): void
    {
        $this->callApi("tasks/{$task}/result", ['result' => ['more' => $more]])->assertOk();
    }

    private function assertFound(int $created, int $updated, int $skipped, bool $more = false): void
    {
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('searches.0.counts', ['created' => $created, 'updated' => $updated, 'skipped' => $skipped])
            ->where('searches.0.has_more', $more));
    }

    /**
     * @return TestResponse<Response>
     */
    private function page(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->get(route('linkedin-searches.index'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function next(): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['browser'], 'versions' => ['linkedin_search' => [1], 'browser_probe' => [1]]]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function callApi(string $path, array $data, ?string $token = null): TestResponse
    {
        // As in a real request, where a helper has no session.
        auth()->forgetGuards();

        return $this->withToken($token ?? $this->token)->postJson("api/helper/v1/{$path}", ['attempt' => 1, ...$data]);
    }

    private function link(User $user): string
    {
        return $this->as($user, fn () => Helper::link('Portátil'))[1];
    }

    private function search(): LinkedInSearch
    {
        return $this->as($this->user, fn () => LinkedInSearch::query()->sole());
    }

    private function job(string $id): JobPosting
    {
        return $this->as($this->user, fn () => JobPosting::query()->where('external_id', $id)->sole());
    }

    private function task(string $id): HelperTask
    {
        return $this->as($this->user, fn () => HelperTask::query()->findOrFail($id));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function as(User $user, Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }
}
