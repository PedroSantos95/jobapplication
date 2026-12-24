<?php

namespace Tests\Feature;

use App\Actions\ImportJobFeed;
use App\Actions\PrepareApplication;
use App\Actions\SaveJobPosting;
use App\Enums\JobSource;
use App\JobFeeds\ItJobs;
use App\JobFeeds\JobFeedRead;
use App\Models\Application;
use App\Models\FitAssessment;
use App\Models\FollowedCompany;
use App\Models\JobFeed;
use App\Models\JobPosting;
use App\Models\SavedJobSearch;
use App\Models\User;
use App\Support\CurrentUser;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class JobMergeTest extends TestCase
{
    use RefreshDatabase;

    private const string TEXT = 'Procuramos uma pessoa para a equipa de produto no Porto. Vai desenvolver em Laravel e Vue, rever código com colegas, falar com clientes todas as semanas e ajudar a escolher o que fazemos a seguir. Pedimos três anos de experiência.';

    private const array JOB = ['title' => 'Programadora Laravel', 'company' => 'Empresa Exemplo', 'location' => 'Porto', 'country' => 'PT', 'description' => self::TEXT];

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->actingAs($this->user);
    }

    public function test_the_same_advert_from_two_sources_appears_once_with_both_links(): void
    {
        $shared = $this->shared('1');
        $own = $this->own(['title' => 'Programadora LARAVEL (m/f)', 'company' => 'Empresa Exemplo, Lda.', 'location' => 'Porto, Porto, Portugal', 'url' => 'https://www.linkedin.com/jobs/view/9']);

        $this->assertListed([[$shared, $own]]);
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('pagination.total', 1)
            ->where('jobs.0.sources', [
                ['id' => $shared->id, 'source' => 'itjobs', 'url' => 'https://itjobs.example/1'],
                ['id' => $own->id, 'source' => 'linkedin', 'url' => 'https://www.linkedin.com/jobs/view/9'],
            ]));
        // Each record stays as its source gave it.
        $this->assertSame('Programadora LARAVEL (m/f)', $own->refresh()->title);
        $this->get(route('jobs.show', $own))->assertInertia(fn (Assert $page) => $page
            ->has('job.same', 1)->where('job.same.0.id', $shared->id)->where('job.separated', false));

        // Found by what only one of them says.
        $this->assertListed([[$shared, $own]], ['source' => ['linkedin']]);
        $this->assertListed([[$shared, $own]], ['q' => '"(m/f)"']);
        // The other person has only the shared one.
        $this->actingAs($this->other);
        $this->assertListed([[$shared]]);
    }

    public function test_the_same_link_is_enough(): void
    {
        $own = $this->own(['title' => 'Outro título', 'url' => 'https://empresa.example/vaga?utm_source=x'], JobSource::Link);
        $this->import(['1' => ['url' => 'http://www.empresa.example/vaga']]);

        $this->assertListed([[$own, $this->imported('1')]]);
    }

    public function test_jobs_that_only_look_alike_stay_apart(): void
    {
        $this->shared('1');

        foreach ([
            'place' => ['location' => 'Lisboa'],
            'no place' => ['location' => null],
            'text' => ['description' => str_replace(['Laravel e Vue', 'três anos'], ['Java e Oracle com turnos à noite', 'dez anos'], self::TEXT).' Trabalho por turnos rotativos ao fim de semana.'],
            'title' => ['title' => 'Programadora Laravel sénior'],
            'company' => ['company' => 'Empresa Exemplar'],
        ] as $case => $data) {
            $job = $this->own([...$data, 'url' => null], JobSource::Text);
            $this->assertNull($job->refresh()->group_id, $case);
        }

        // Too short to be evidence.
        [$a, $b] = [$this->own(['description' => 'Curto.', 'company' => 'C']), $this->shared('2', ['description' => 'Curto.', 'company' => 'C'])];
        $this->runImport();
        $this->assertNull($a->refresh()->group_id ?? $b->refresh()->group_id);
    }

    public function test_two_jobs_of_one_source_are_never_the_same(): void
    {
        [$one, $two] = [$this->shared('1'), $this->shared('2')];
        $this->assertListed([[$two], [$one]]);

        // With two that fit there is no telling which one it is.
        $own = $this->own();
        $this->assertListed([[$own], [$two], [$one]]);

        // Nor is a link that a source gives to all its jobs.
        $all = 'https://empresa.example/carreiras';
        $three = $this->shared('3', ['title' => 'Três', 'url' => $all]);
        $four = $this->shared('4', ['title' => 'Quatro', 'url' => $all]);
        $link = $this->own(['title' => 'Cinco', 'url' => $all], JobSource::Link);
        $this->assertNull($link->refresh()->group_id ?? $three->refresh()->group_id ?? $four->refresh()->group_id);
    }

    public function test_an_import_finds_jobs_people_already_had_for_each_of_them(): void
    {
        $own = $this->own();
        $theirs = $this->as($this->other, fn () => $this->own());
        $this->import(['1' => []]);
        $shared = $this->imported('1');

        $this->assertListed([[$own, $shared]]);
        $this->actingAs($this->other);
        $this->assertListed([[$theirs, $shared]]);
        $this->assertNull($shared->refresh()->group_id);

        // A second import changes nothing, and does not count this as a change.
        $this->import(['1' => []]);
        $this->assertSame(0, JobFeed::of(JobSource::ItJobs)->counts['updated'] ?? null);
        $this->assertListed([[$theirs, $shared]]);
    }

    public function test_jobs_separated_by_a_person_stay_separate_after_the_next_imports(): void
    {
        $this->import(['1' => []]);
        $shared = $this->imported('1');
        $own = $this->own();
        $theirs = $this->as($this->other, fn () => $this->own());
        $this->assertListed([[$shared, $own]]);

        $this->from(route('jobs.show', $shared))->post(route('jobs.separate', $own))->assertRedirect(route('jobs.show', $shared));
        $this->post(route('jobs.separate', $own));
        $this->assertListed([[$own], [$shared]]);

        $this->import(['1' => ['description' => self::TEXT.' Atualizado.']]);
        app(SaveJobPosting::class)->import(JobSource::LinkedIn, [...self::JOB, 'external_id' => $own->external_id, 'description' => self::TEXT.' Atualizado.']);
        $this->assertListed([[$own], [$shared]]);
        $this->get(route('jobs.show', $own))->assertInertia(fn (Assert $page) => $page->where('job.same', [])->where('job.separated', true));

        // Only for this person.
        $this->actingAs($this->other);
        $this->assertListed([[$shared, $theirs]]);

        $this->actingAs($this->user)->delete(route('jobs.unite', $own))->assertRedirect();
        $this->assertListed([[$shared, $own]]);
    }

    public function test_a_shared_job_is_separated_only_for_one_person(): void
    {
        $shared = $this->shared('1');
        $company = $this->company('1');
        $this->follow($company);
        $this->as($this->other, fn () => $this->follow($company));
        $this->assertListed([[$shared, $company]]);

        $this->post(route('jobs.separate', $shared));
        $this->assertListed([[$company], [$shared]]);
        $this->actingAs($this->other);
        $this->assertListed([[$shared, $company]]);
    }

    public function test_a_group_never_shows_a_job_of_a_company_the_person_does_not_follow(): void
    {
        $company = $this->company('1');
        $shared = $this->shared('1');
        $this->as($this->other, fn () => $this->follow($company));
        $this->save();
        $this->as($this->other, $this->save(...));
        $only = $this->company('2', ['title' => 'Só na empresa']);

        $this->assertListed([[$shared]]);
        $this->assertListed([], ['source' => ['greenhouse']]);
        $this->assertListed([], ['q' => '"so na empresa"']);
        $this->assertNew(0);
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->where('sources', ['itjobs']))->assertDontSee('greenhouse.example');
        $this->get(route('jobs.show', $shared))->assertInertia(fn (Assert $page) => $page->where('job.same', []))->assertDontSee('greenhouse.example');

        $this->actingAs($this->other);
        $this->assertListed([[$only], [$company, $shared]]);
        $this->assertNew(1);

        // From the moment it is followed, and no longer than that.
        $this->actingAs($this->user);
        $follow = $this->follow($company);
        $this->assertListed([[$only], [$company, $shared]]);
        $follow->delete();
        $this->assertListed([[$shared]]);
    }

    public function test_archive_score_and_application_count_for_the_whole_group(): void
    {
        $shared = $this->shared('1');
        $own = $this->own();
        FitAssessment::create(['job_posting_id' => $own->id, 'profile_version' => 'x', 'advert_hash' => 'x', 'prompt_version' => 1, 'rules' => ['conflicts' => [], 'confirm' => []], 'assessed_at' => now(), 'score' => 80]);
        $application = new Application(['job_posting_id' => $own->id, 'language' => 'pt', 'job_title' => 'T', 'job_company' => 'E', 'job_description' => 'D']);
        $application->forceFill(['state' => 'sent'])->save();

        $this->get(route('jobs.show', $shared))->assertInertia(fn (Assert $page) => $page->where('applicationId', $application->id)->where('fit.score', 80));
        $this->assertListed([[$shared, $own]], ['applied' => 1, 'score' => 80, 'source' => ['itjobs']]);
        $this->assertListed([], ['applied' => 0]);
        // One application for a job, whichever advert it is asked from.
        $this->post(route('applications.store', $shared), ['language' => 'pt'])->assertRedirect(route('applications.show', $application));
        $this->assertSame($application->id, app(PrepareApplication::class)->find($shared)?->id);
        $this->assertDatabaseCount('applications', 1);

        $this->patch(route('jobs.archive', $own));
        $this->assertListed([]);
        $this->assertListed([[$shared, $own]], ['archived' => 1]);
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page->where('archivedCount', 1));
        $this->get(route('jobs.show', $shared))->assertInertia(fn (Assert $page) => $page->whereNot('job.archived_at', null));
        $this->patch(route('jobs.restore', $shared));
        $this->assertListed([[$shared, $own]]);
        $this->assertDatabaseCount('job_archives', 0);
    }

    public function test_a_job_already_seen_at_another_source_is_not_new(): void
    {
        $this->own();
        $this->save();
        $this->import(['1' => [], '2' => ['title' => 'Mesmo nova']]);

        $this->assertNew(1);
    }

    public function test_a_group_stays_open_while_one_source_has_it(): void
    {
        $this->import(['1' => [], '2' => ['title' => 'Outra']]);
        $shared = $this->imported('1');
        $own = $this->own();
        $this->import(['2' => ['title' => 'Outra']]);

        $this->assertNotNull($shared->refresh()->closed_at);
        $this->get(route('jobs.index', ['q' => 'laravel programadora']))->assertInertia(fn (Assert $page) => $page
            ->has('jobs', 1)->where('jobs.0.id', $own->id)->where('jobs.0.closed_at', null)->has('jobs.0.sources', 2));
    }

    public function test_a_person_never_joins_two_groups_that_everybody_sees_apart(): void
    {
        $shared = $this->shared('1');
        $company = $this->company('1', ['title' => 'Outro título', 'url' => 'https://empresa.example/vaga']);
        // Before it is followed, or adding the link would open that job.
        $own = $this->own(['url' => 'https://empresa.example/vaga'], JobSource::Link);
        $this->follow($company);

        // The link is the better evidence.
        $this->assertListed([[$company, $own], [$shared]]);
        $this->assertNull($shared->refresh()->group_id);
    }

    public function test_nobody_separates_the_job_of_another_person(): void
    {
        $theirs = $this->as($this->other, fn () => $this->own());

        $this->post(route('jobs.separate', $theirs->id))->assertNotFound();
        $this->delete(route('jobs.unite', $theirs->id))->assertNotFound();
        $this->assertDatabaseCount('job_separations', 0);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function own(array $data = [], JobSource $source = JobSource::LinkedIn): JobPosting
    {
        static $id = 5000;
        $id++;

        return app(SaveJobPosting::class)->handle($source, [...self::JOB, 'external_id' => $source === JobSource::LinkedIn ? (string) $id : null, ...$data]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function shared(string $id, array $data = []): JobPosting
    {
        return app(SaveJobPosting::class)->share(JobFeed::of(JobSource::ItJobs), $id, [...self::JOB, 'url' => "https://itjobs.example/{$id}", ...$data]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function company(string $id, array $data = []): JobPosting
    {
        $feed = JobFeed::query()->firstOrCreate(['source' => JobSource::Greenhouse, 'board_key' => 'exemplo'], ['board' => 'exemplo', 'name' => 'Empresa Exemplo']);

        return app(SaveJobPosting::class)->share($feed, $id, [...self::JOB, 'url' => "https://greenhouse.example/{$id}", ...$data]);
    }

    private function follow(JobPosting $job): FollowedCompany
    {
        return FollowedCompany::create(['job_feed_id' => $job->job_feed_id]);
    }

    private function save(): void
    {
        SavedJobSearch::create(['name' => 'Todas', 'filters' => ['location' => 'porto'], 'last_seen_job_id' => (int) JobPosting::query()->max('id')]);
    }

    /**
     * What ITJobs has now, through the real import.
     *
     * @param  array<array-key, array<string, mixed>>  $offers
     */
    private function import(array $offers): void
    {
        foreach ($offers as $id => $data) {
            $jobs[$id] = [...self::JOB, 'url' => "https://itjobs.example/{$id}", ...$data];
        }

        $this->mock(ItJobs::class, fn ($mock) => $mock->shouldReceive(['isConfigured' => true, 'read' => new JobFeedRead($jobs ?? [])]));
        $feed = JobFeed::of(JobSource::ItJobs);
        $feed->turn(true, $this->user);
        $this->assertTrue(app(ImportJobFeed::class)->handle($feed));
        $this->assertNull($feed->refresh()->problem);
    }

    /** Again, with what is there. */
    private function runImport(): void
    {
        $this->import(JobFeed::of(JobSource::ItJobs)->jobs()->get()->mapWithKeys(fn (JobPosting $job) => [
            $job->external_id => $job->only(['title', 'company', 'location', 'country', 'description', 'url']),
        ])->all());
    }

    private function imported(string $id): JobPosting
    {
        return JobFeed::of(JobSource::ItJobs)->jobs()->where('external_id', $id)->sole();
    }

    private function as(User $user, Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }

    /**
     * @param  list<list<JobPosting>>  $groups  In order, each with all its jobs
     * @param  array<string, mixed>  $query
     */
    private function assertListed(array $groups, array $query = []): void
    {
        $jobs = $this->get(route('jobs.index', $query))->assertOk()->inertiaProps('jobs');
        $this->assertSame(
            array_map(fn (array $group) => array_column($group, 'id'), $groups),
            array_map(fn (array $job) => array_column($job['sources'], 'id'), $jobs),
        );
    }

    private function assertNew(int $count): void
    {
        $id = SavedJobSearch::query()->sole()->id;
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $page) => $page->where('newJobs', [$id => $count])));
    }
}
