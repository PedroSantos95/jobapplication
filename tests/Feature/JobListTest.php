<?php

namespace Tests\Feature;

use App\Enums\JobSource;
use App\Models\Application;
use App\Models\FitAssessment;
use App\Models\JobPosting;
use App\Models\SavedJobSearch;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class JobListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->actingAs($this->user);
    }

    public function test_words_are_found_in_title_company_and_description_without_accents_or_case(): void
    {
        $title = $this->job(['title' => 'Técnico de PROGRAMAÇÃO']);
        $company = $this->job(['company' => 'Programação Exemplo, Lda.']);
        $text = $this->job(['description' => "Gosta de\nprogramação em C++? 100% remoto"]);
        $this->job(['title' => 'Designer']);

        $this->assertFound([$text, $company, $title], ['q' => 'programacao']);
        $this->assertFound([$title], ['q' => 'Programação técnico']);
        $this->assertFound([], ['q' => 'programacao designer']);
        $this->assertFound([$text], ['q' => '"de programação em"']);
        $this->assertFound([$text], ['q' => 'c++']);
        // Signs that mean something to the database are only text.
        $this->assertFound([$text], ['q' => '100%']);
        $this->assertFound([], ['q' => 'p_ogramacao']);
        $this->assertFound([], ['q' => '!']);
        $this->assertFound([$title], ['q' => 'programacao', 'exclude' => 'exemplo c++']);
    }

    public function test_a_changed_job_is_found_by_its_new_words(): void
    {
        $job = $this->job(['title' => 'Antigo']);
        $job->update(['title' => 'Função nova']);

        $this->assertFound([$job], ['q' => 'funcao']);
        $this->assertFound([], ['q' => 'antigo']);
    }

    public function test_place_mode_source_and_date(): void
    {
        $lisbon = $this->job(['location' => 'Lisboa', 'country' => 'PT', 'work_mode' => 'hybrid', 'published_at' => now()->subDays(3)]);
        $evora = $this->job(['location' => 'Évora', 'work_mode' => 'remote', 'source' => 'link', 'published_at' => now()->subDays(20)]);
        $unknown = $this->job(['source' => 'linkedin']);

        $this->assertFound([$evora], ['location' => 'evora']);
        $this->assertFound([$lisbon], ['location' => 'portugal']);
        $this->assertFound([$evora, $lisbon], ['work_mode' => ['remote', 'hybrid']]);
        $this->assertFound([$unknown, $evora], ['source' => ['linkedin', 'link']]);
        // Without a date it counts from when it was added.
        $this->assertFound([$unknown], ['posted_within' => 'day']);
        $this->assertFound([$unknown, $lisbon], ['posted_within' => 'week']);
        $this->assertFound([$unknown, $evora, $lisbon], ['posted_within' => 'month']);
        $this->assertFound([$evora], ['work_mode' => ['remote'], 'location' => 'Évora', 'posted_within' => 'month']);
    }

    public function test_a_salary_counts_only_when_it_is_known(): void
    {
        $year = $this->job(['salary_min' => 20000, 'salary_max' => 30000, 'salary_currency' => 'EUR', 'salary_period' => 'year']);
        $month = $this->job(['salary_min' => 2500, 'salary_currency' => 'EUR', 'salary_period' => 'month']);
        $unknown = $this->job();
        $dollars = $this->job(['salary_max' => 90000, 'salary_currency' => 'USD', 'salary_period' => 'year']);

        $this->assertFound([$month, $year], ['salary' => 30000]);
        $this->assertFound([$month], ['salary' => 35000]);
        $this->assertFound([$dollars, $unknown, $month], ['salary' => 35000, 'unknown_salary' => 1]);
    }

    public function test_score_and_whether_the_person_applied_are_only_theirs(): void
    {
        [$sent, $draft, $withdrawn, $none] = [$this->job(), $this->job(), $this->job(), $this->job()];
        $this->assess($sent, 90);
        $this->assess($sent, 60);
        $this->assess($draft, 75);
        $this->apply($sent, 'interview');
        $this->apply($draft, 'approved');
        $this->apply($withdrawn, 'withdrawn')->events()->create([
            'kind' => 'change', 'from_state' => 'sent', 'to_state' => 'withdrawn', 'source' => 'user', 'occurred_at' => now(), 'recorded_at' => now(),
        ]);

        // The newest score counts.
        $this->assertFound([$draft], ['score' => 70]);
        $this->assertFound([$draft, $sent], ['score' => 60]);
        $this->assertFound([$withdrawn, $sent], ['applied' => 1]);
        $this->assertFound([$none, $draft], ['applied' => 0]);
    }

    public function test_closed_and_expired_jobs_are_hidden_until_asked_for(): void
    {
        $open = $this->job(['expires_at' => now()->addMinute()]);
        $closed = $this->job(['closed_at' => now()->subDay()]);
        $expired = $this->job(['expires_at' => now()->subMinute()]);

        $this->assertFound([$open]);
        $this->assertFound([$expired, $closed, $open], ['closed' => 1])->assertInertia(fn (Assert $page) => $page
            ->where('jobs.0.expired', true)->where('jobs.1.expired', false)->whereNot('jobs.1.closed_at', null)->where('jobs.2.expired', false));

        // The archive keeps everything that was put there.
        $this->patch(route('jobs.archive', $closed));
        $this->assertFound([$closed], ['archived' => 1]);
        $this->assertFound([$expired, $open], ['closed' => 1]);
    }

    public function test_a_job_open_for_more_than_60_days_is_marked_as_old(): void
    {
        $this->job(['published_at' => now()->subDays(61)]);
        $this->job(['published_at' => now()->subDays(60)]);
        $closed = $this->job(['published_at' => now()->subDays(90), 'closed_at' => now()]);

        $this->get(route('jobs.index', ['closed' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.0.old', false)->where('jobs.1.old', false)->where('jobs.2.old', true));
        $this->get(route('jobs.show', $closed))->assertInertia(fn (Assert $page) => $page->where('job.old', false));

        // Without a date of its own, from when it was added.
        $added = $this->job();
        $this->travel(61)->days();
        $this->get(route('jobs.show', $added))->assertInertia(fn (Assert $page) => $page->where('job.old', true));
    }

    public function test_the_list_has_pages_and_keeps_the_filters(): void
    {
        for ($i = 1; $i <= 27; $i++) {
            $jobs[] = $this->job(['title' => "Vaga {$i}"]);
        }

        $this->job(['title' => 'Outra']);
        $this->get(route('jobs.index', ['q' => 'vaga']))->assertInertia(fn (Assert $page) => $page
            ->has('jobs', 25)->where('jobs.0.title', 'Vaga 27')->where('pagination', ['total' => 27, 'page' => 1, 'pages' => 2]));

        // A page that is not there gives the last one.
        foreach ([2, 9] as $number) {
            $this->assertFound([$jobs[1], $jobs[0]], ['q' => 'vaga', 'page' => $number])
                ->assertInertia(fn (Assert $page) => $page->where('pagination.page', 2)->where('filters', ['q' => 'vaga']));
        }

        $this->assertFound([], ['q' => 'nada', 'page' => 3])->assertInertia(fn (Assert $page) => $page
            ->where('pagination', ['total' => 0, 'page' => 1, 'pages' => 1])->where('hasJobs', true));
    }

    public function test_an_address_that_makes_no_sense_is_ignored(): void
    {
        $job = $this->job();

        $this->assertFound([$job], [
            'q' => ['x'], 'work_mode' => 'casa', 'source' => [['a']], 'posted_within' => 'ano', 'salary' => '-5', 'score' => '1000',
            'applied' => 'talvez', 'closed' => 'x', 'location' => "\xff", 'unknown_salary' => 1, 'page' => 'dois', 'sort' => ['fit'],
        ])->assertInertia(fn (Assert $page) => $page->where('filters', []));
    }

    public function test_jobs_of_another_person_never_appear_in_any_filter(): void
    {
        $this->asOther(fn () => $this->job(['title' => 'Segredo', 'source' => 'linkedin']));

        foreach ([[], ['q' => 'segredo'], ['closed' => 1], ['applied' => 0], ['archived' => 1]] as $query) {
            $this->assertFound([], $query)->assertInertia(fn (Assert $page) => $page->where('hasJobs', false)->where('sources', []));
        }
    }

    public function test_a_search_is_saved_opened_and_tells_what_is_new(): void
    {
        $this->job(['title' => 'Laravel antiga']);
        $this->post(route('job-searches.store'), ['name' => 'Laravel', 'filters' => ['q' => 'laravel', 'lixo' => 'x', 'salary' => '']])
            ->assertRedirect(route('jobs.index', ['q' => 'laravel']));
        $search = SavedJobSearch::query()->sole();
        $this->assertSame(['q' => 'laravel'], $search->filters);
        $this->assertNew([$search->id => 0]);

        // In the same second, and only what fits, is open and was not put aside.
        $new = $this->job(['title' => 'Laravel nova']);
        $this->job(['title' => 'Designer']);
        $this->job(['title' => 'Laravel fechada', 'closed_at' => now()]);
        $this->patch(route('jobs.archive', $this->job(['title' => 'Laravel arquivada'])));
        $this->asOther(fn () => $this->job(['title' => 'Laravel de outra pessoa']));
        $this->assertNew([$search->id => 1]);

        // Looking at the list is not a visit to the search.
        $this->get(route('jobs.index', ['q' => 'laravel']));
        $this->assertNew([$search->id => 1]);

        $this->post(route('job-searches.open', $search))->assertRedirect(route('jobs.index', ['q' => 'laravel']));
        $this->assertNew([$search->id => 0]);
        $this->get(route('jobs.index', ['q' => 'laravel']))->assertInertia(fn (Assert $page) => $page
            ->where('jobs.0.id', $new->id)
            ->where('searches', [['id' => $search->id, 'name' => 'Laravel', 'filters' => ['q' => 'laravel']]]));

        $this->from(route('jobs.index'))->delete(route('job-searches.destroy', $search))->assertRedirect(route('jobs.index'));
        $this->assertDatabaseCount('saved_job_searches', 0);
    }

    public function test_a_search_needs_a_name_of_its_own_and_a_filter(): void
    {
        $this->save('Uma')->assertSessionHasNoErrors();
        $this->save('Uma')->assertSessionHasErrors(['name' => __('jobs.search.name_taken')]);
        $this->save('')->assertSessionHasErrors('name');
        $this->save('Vazia', ['q' => ' '])->assertSessionHasErrors(['name' => __('jobs.search.no_filters')]);

        for ($i = 2; $i <= SavedJobSearch::MAX; $i++) {
            $this->save("Pesquisa {$i}")->assertSessionHasNoErrors();
        }

        $this->save('Mais uma')->assertSessionHasErrors('name');
        $this->assertSame(SavedJobSearch::MAX, SavedJobSearch::query()->count());

        // The names and the limit are of each person.
        $this->actingAs($this->other);
        $this->save('Uma')->assertSessionHasNoErrors();
    }

    public function test_saved_searches_and_their_counts_are_private(): void
    {
        $this->save('Minha');
        $search = SavedJobSearch::query()->sole();
        $this->job(['title' => 'Laravel']);

        $this->actingAs($this->other);
        $this->post(route('job-searches.open', $search->id))->assertNotFound();
        $this->delete(route('job-searches.destroy', $search->id))->assertNotFound();
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->where('searches', []));
        $this->assertNew([]);
        $this->assertDatabaseHas('saved_job_searches', ['id' => $search->id, 'last_seen_job_id' => 0]);

        auth()->logout();
        $this->save('Visita')->assertRedirect(route('login'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function job(array $data = []): JobPosting
    {
        return JobPosting::create(['source' => JobSource::Text, 'title' => 'Vaga', 'company' => 'Empresa', 'description' => 'Texto.', ...$data])->refresh();
    }

    private function assess(JobPosting $job, int $score): void
    {
        FitAssessment::create(['job_posting_id' => $job->id, 'profile_version' => 'x', 'advert_hash' => 'x', 'prompt_version' => 1, 'rules' => [], 'assessed_at' => now(), 'score' => $score]);
    }

    private function apply(JobPosting $job, string $state): Application
    {
        $application = new Application(['job_posting_id' => $job->id, 'language' => 'pt', 'job_title' => 'T', 'job_company' => 'E', 'job_description' => 'D']);
        $application->forceFill(['state' => $state])->save();

        return $application;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function save(string $name, array $filters = ['q' => 'laravel']): TestResponse
    {
        return $this->post(route('job-searches.store'), ['name' => $name, 'filters' => $filters]);
    }

    private function asOther(callable $callback): void
    {
        app(CurrentUser::class)->run($this->other, fn () => $callback());
    }

    /**
     * @param  list<JobPosting>  $jobs  In order
     * @param  array<string, mixed>  $query
     */
    private function assertFound(array $jobs, array $query = []): TestResponse
    {
        $response = $this->get('/jobs?'.http_build_query($query))->assertOk();
        $this->assertSame(array_column($jobs, 'id'), array_column($response->inertiaProps('jobs'), 'id'), json_encode($query, JSON_INVALID_UTF8_SUBSTITUTE) ?: '');

        return $response;
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function assertNew(array $counts): void
    {
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->missing('newJobs')
            ->loadDeferredProps(fn (Assert $page) => $page->where('newJobs', $counts)));
    }
}
