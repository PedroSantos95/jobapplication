<?php

namespace Tests\Feature;

use App\Actions\SaveJobPosting;
use App\Enums\JobSource;
use App\Models\JobPosting;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class JobPostingTest extends TestCase
{
    use RefreshDatabase;

    private const string LINK = 'https://empresa.example/vagas/1';

    private const array JOB = ['title' => 'Programadora', 'company' => 'Empresa Exemplo', 'description' => 'Trabalho em Laravel.'];

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.215.14']);
        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->actingAs($this->user);
    }

    public function test_a_job_is_added_by_text_only(): void
    {
        $this->post(route('jobs.store'), [...self::JOB, 'url' => '', 'location' => 'Porto', 'work_mode' => 'hybrid'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('jobs.show', JobPosting::query()->sole()));

        $this->get(route('jobs.show', JobPosting::query()->sole()))->assertInertia(fn (Assert $page) => $page
            ->component('jobs/Show')
            ->where('job.title', 'Programadora')
            ->where('job.company', 'Empresa Exemplo')
            ->where('job.location', 'Porto')
            ->where('job.work_mode', 'hybrid')
            ->where('job.source', 'text')
            ->where('job.url', null)
            ->where('job.added_at', '2027-01-15T12:00:00.000000Z')
            ->missing('job.user_id'));
    }

    public function test_title_company_and_description_are_required(): void
    {
        $this->post(route('jobs.store'), ['url' => self::LINK, 'title' => ' ', 'description' => "\n"])->assertSessionHasErrors([
            'title' => 'O campo título é obrigatório.',
            'company' => 'O campo empresa é obrigatório.',
            'description' => 'O campo descrição é obrigatório.',
        ]);
        $this->assertSame(0, JobPosting::query()->count());
    }

    public function test_values_that_do_not_fit_are_refused(): void
    {
        foreach ([
            'url' => 'javascript:alert(1)', 'work_mode' => 'any', 'contract_type' => 'x', 'country' => 'Portugal',
            'salary_min' => 'muito', 'published_at' => 'ontem à tarde', 'title' => str_repeat('a', 256),
            'description' => str_repeat('a', 50001), 'company' => ['a'],
        ] as $field => $value) {
            $this->post(route('jobs.store'), [...self::JOB, $field => $value])->assertSessionHasErrors($field);
        }

        $this->assertSame(0, JobPosting::query()->count());
    }

    public function test_a_link_is_read_into_the_form_and_saved_with_its_details(): void
    {
        $this->fakePage('structured');

        $read = $this->postJson(route('jobs.read-link'), ['url' => self::LINK])
            ->assertOk()
            ->assertJsonPath('status', 'read')
            ->assertJsonPath('job.title', 'Programadora Laravel & Vue')
            ->json('job');
        $this->assertSame(0, JobPosting::query()->count());

        $this->post(route('jobs.store'), [...$read, 'url' => self::LINK])->assertSessionHasNoErrors();

        $job = JobPosting::query()->sole();
        $this->assertSame(JobSource::Link, $job->source);
        $this->assertSame(self::LINK, $job->url);
        $this->assertSame('30000.00', $job->salary_min);
        $this->assertSame('2026-06-30 23:00:00', $job->getRawOriginal('published_at'));
        $this->assertStringNotContainsString('hacked', $job->description);
    }

    public function test_a_page_without_data_asks_for_the_text(): void
    {
        $this->fakePage('plain');

        $this->postJson(route('jobs.read-link'), ['url' => self::LINK])
            ->assertOk()
            ->assertExactJson(['status' => 'failed', 'message' => __('jobs.read_failed')]);
    }

    public function test_reading_needs_a_valid_link(): void
    {
        foreach (['', 'texto', 'ftp://empresa.example'] as $link) {
            $this->postJson(route('jobs.read-link'), ['url' => $link])->assertUnprocessable()->assertJsonValidationErrors('url');
        }
    }

    public function test_linkedin_links_are_saved_and_never_opened(): void
    {
        Http::fake();
        $link = 'https://www.linkedin.com/jobs/view/programadora-4012345678/?trk=x';

        $this->postJson(route('jobs.read-link'), ['url' => $link])->assertJson(['status' => 'failed', 'message' => __('jobs.read_linkedin')]);
        $this->post(route('jobs.store'), [...self::JOB, 'url' => $link])->assertSessionHasNoErrors();

        $job = JobPosting::query()->sole();
        $this->assertSame(JobSource::LinkedIn, $job->source);
        $this->assertSame('4012345678', $job->external_id);
        $this->assertSame($link, $job->url);
        Http::assertNothingSent();
    }

    public function test_the_same_link_opens_the_existing_job(): void
    {
        Http::fake();
        $this->add(['url' => self::LINK]);
        $job = JobPosting::query()->sole();
        $again = 'http://www.empresa.example/vagas/1/?utm_source=x#topo';

        $this->post(route('jobs.store'), [...self::JOB, 'title' => 'Outro', 'url' => $again])->assertRedirect(route('jobs.show', $job));
        $this->postJson(route('jobs.read-link'), ['url' => $again])->assertExactJson(['status' => 'existing', 'id' => $job->id]);

        $this->assertSame('Programadora', JobPosting::query()->sole()->title);
        Http::assertNothingSent();
    }

    public function test_two_people_can_save_the_same_link(): void
    {
        $this->add(['url' => self::LINK]);
        $this->actingAs($this->other);
        $this->add(['url' => self::LINK]);

        $this->assertSame(1, JobPosting::query()->count());
        $this->assertDatabaseCount('job_postings', 2);
    }

    public function test_jobs_without_a_link_are_all_kept(): void
    {
        $this->add();
        $this->add();

        $this->assertSame(2, JobPosting::query()->count());
    }

    public function test_a_job_is_archived_and_brought_back(): void
    {
        $this->add(['url' => self::LINK]);
        $job = JobPosting::query()->sole();

        $this->patch(route('jobs.archive', $job))->assertRedirect(route('jobs.show', $job));
        $this->assertListed([], [$job->id]);

        // Adding the link again does not bring it back by itself.
        $this->add(['url' => self::LINK]);
        $this->assertNotNull($job->refresh()->archived_at);

        $this->patch(route('jobs.restore', $job))->assertRedirect(route('jobs.show', $job));
        $this->assertListed([$job->id], []);
    }

    public function test_a_script_in_the_description_is_only_text(): void
    {
        $this->add(['description' => "Olá <script>alert('x')</script>"]);
        $job = JobPosting::query()->sole();

        $this->assertSame("Olá <script>alert('x')</script>", $job->description);
        $this->get(route('jobs.show', $job))->assertOk()->assertDontSee("<script>alert('x')", false);
    }

    public function test_jobs_of_another_person_are_not_found(): void
    {
        $job = app(CurrentUser::class)->run($this->other, fn () => app(SaveJobPosting::class)
            ->handle(JobSource::Link, [...self::JOB, 'url' => self::LINK]));

        $this->get(route('jobs.show', $job->id))->assertNotFound();
        $this->patch(route('jobs.archive', $job->id))->assertNotFound();
        $this->patch(route('jobs.restore', $job->id))->assertNotFound();
        $this->assertListed([], []);
        $this->fakePage('structured');
        $this->postJson(route('jobs.read-link'), ['url' => self::LINK])->assertJsonPath('status', 'read');

        $this->assertDatabaseHas('job_postings', ['id' => $job->id, 'archived_at' => null]);
    }

    public function test_a_visitor_can_do_nothing(): void
    {
        auth()->logout();

        $this->post(route('jobs.store'), self::JOB)->assertRedirect(route('login'));
        $this->postJson(route('jobs.read-link'), ['url' => self::LINK])->assertUnauthorized();
    }

    public function test_a_person_cannot_set_what_only_imports_know(): void
    {
        $this->add(['external_id' => '9', 'easy_apply' => true, 'source' => 'linkedin', 'user_id' => $this->other->id, 'archived_at' => now()]);
        $job = JobPosting::query()->sole();

        $this->assertNull($job->external_id);
        $this->assertNull($job->easy_apply);
        $this->assertSame(JobSource::Text, $job->source);
        $this->assertNull($job->archived_at);
    }

    public function test_an_import_finds_its_job_by_external_id_or_link(): void
    {
        $jobs = app(SaveJobPosting::class);
        $first = $jobs->handle(JobSource::LinkedIn, [...self::JOB, 'external_id' => '77']);
        $this->assertTrue($first->wasRecentlyCreated);

        $again = $jobs->handle(JobSource::LinkedIn, [...self::JOB, 'url' => 'https://www.linkedin.com/jobs/view/77']);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame($first->id, $again->id);

        // The same number at another source is another job.
        $this->assertTrue($jobs->handle(JobSource::Link, [...self::JOB, 'external_id' => '77'])->wasRecentlyCreated);
    }

    public function test_an_import_is_validated_too(): void
    {
        $this->expectException(ValidationException::class);
        app(SaveJobPosting::class)->handle(JobSource::LinkedIn, ['title' => 'Sem empresa']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function add(array $data = []): void
    {
        $this->post(route('jobs.store'), [...self::JOB, ...$data])->assertSessionHasNoErrors();
    }

    /**
     * @param  list<int>  $active
     * @param  list<int>  $archived
     */
    private function assertListed(array $active, array $archived): void
    {
        foreach ([[[], $active], [['archived' => 1], $archived]] as [$query, $ids]) {
            $this->get(route('jobs.index', $query))->assertInertia(fn (Assert $page) => $page
                ->where('archivedCount', count($archived))
                ->where('jobs', fn ($jobs) => collect($jobs)->pluck('id')->all() === $ids));
        }
    }

    private function fakePage(string $name): void
    {
        Http::fake(['empresa.example/*' => Http::response(
            (string) file_get_contents(base_path("tests/Fixtures/job-pages/{$name}.html")),
            200,
            ['Content-Type' => 'text/html; charset=utf-8'],
        )]);
    }
}
