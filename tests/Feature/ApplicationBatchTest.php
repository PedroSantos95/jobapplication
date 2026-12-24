<?php

namespace Tests\Feature;

use App\Actions\PrepareBatch;
use App\Enums\ApplicationState;
use App\Enums\HelperTaskState;
use App\Models\Application;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use App\Models\HelperTask;
use App\Models\JobPosting;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApplicationTestCase;

class ApplicationBatchTest extends ApplicationTestCase
{
    private const array READY = ['claude' => 'ready', 'codex' => 'ready'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->getReady();
    }

    public function test_several_jobs_get_a_task_each_and_the_others_say_why_not(): void
    {
        $this->prepare();
        $open = $this->jobs(2);
        $english = $this->job(['title' => 'Developer', 'description' => 'We are looking for a developer to work with the team on our products.']);
        $expired = $this->job(['title' => 'Antiga', 'expires_at' => now()->subDay()]);
        $closed = $this->job(['title' => 'Fechada', 'closed_at' => now()->subDay()]);

        // In the order of the request.
        $batch = $this->batch([$open[1], $this->job, $english, $expired, $open[0], $closed]);

        $this->assertDatabaseCount('helper_tasks', 1 + 3);
        $this->get(route('batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->component('applications/Batch')
            ->has('items', 6)
            ->where('items.0.job_title', $open[1]->title)->where('items.0.state', 'waiting')->where('items.0.left_out', null)
            ->where('items.1.state', 'left_out')->where('items.1.left_out', 'has_application')
            ->where('items.1.application_id', Application::query()->where('job_posting_id', $this->job->id)->sole()->id)
            ->where('items.3.left_out', 'closed')->where('items.3.application_id', null)
            ->where('items.5.left_out', 'closed'));
        $this->assertSame(
            [$open[1]->id, $english->id, $open[0]->id],
            HelperTask::query()->oldest('id')->get()->skip(1)
                ->map(fn (HelperTask $task) => Application::query()->findOrFail($task->input?->application_id)->job_posting_id)->values()->all(),
        );
        $this->assertSame(['en', 'pt'], [
            Application::query()->where('job_posting_id', $english->id)->sole()->language->value,
            Application::query()->where('job_posting_id', $open[0]->id)->sole()->language->value,
        ]);
    }

    public function test_the_same_request_twice_makes_one_batch(): void
    {
        $jobs = $this->jobs(3);
        $key = (string) Str::uuid();

        $first = $this->batch($jobs, ['key' => $key]);
        $again = $this->batch($jobs, ['key' => strtoupper($key)]);
        $this->assertTrue($first->is($again));

        // Another request finds that every job has an application by now.
        $this->from(route('jobs.index'))->send($jobs)->assertRedirect(route('jobs.index'));
        $this->assertDatabaseCount('application_batches', 1);
        $this->assertDatabaseCount('application_batch_items', 3);
        $this->assertDatabaseCount('applications', 3);
        $this->assertDatabaseCount('helper_tasks', 3);

        // The key of one person says nothing about another.
        $this->assertNull(app(CurrentUser::class)->run($this->other, fn () => ApplicationBatch::query()->firstWhere('request_key', $key)));
    }

    public function test_the_same_job_from_two_sources_counts_once(): void
    {
        [$one, $two] = $this->jobs(2);
        DB::table('job_postings')->whereIn('id', [$one->id, $two->id])->update(['group_id' => $one->id]);

        $batch = $this->batch([$one, $two]);
        $this->assertDatabaseCount('applications', 1);
        $this->assertSame([null, 'has_application'], $batch->items->map(fn (ApplicationBatchItem $item) => $item->left_out?->value)->all());
        $this->get(route('jobs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('jobs', fn ($jobs) => collect($jobs)->firstWhere('title', $one->title)['application_id'] === Application::query()->sole()->id
                && collect($jobs)->firstWhere('title', $this->job->title)['application_id'] === null));
    }

    public function test_a_job_closed_in_one_place_is_prepared_from_the_other(): void
    {
        [$closed, $open] = $this->jobs(2);
        DB::table('job_postings')->whereIn('id', [$closed->id, $open->id])->update(['group_id' => $closed->id]);
        DB::table('job_postings')->where('id', $closed->id)->update(['closed_at' => now()]);

        $this->batch([$closed]);
        $this->assertSame($open->id, Application::query()->sole()->job_posting_id);
    }

    public function test_wrong_requests_create_nothing(): void
    {
        $jobs = $this->jobs(PrepareBatch::MAX_JOBS + 1);
        $foreign = app(CurrentUser::class)->run($this->other, fn () => $this->job());

        $this->send($jobs)->assertSessionHasErrors('jobs');
        $this->send([])->assertSessionHasErrors('jobs');
        $this->send([$jobs[0], $jobs[0]])->assertSessionHasErrors('jobs.0');
        $this->send([$jobs[0]], ['key' => 'x'])->assertSessionHasErrors('key');
        $this->send([$jobs[0]], ['language' => 'fr'])->assertSessionHasErrors('language');
        $this->send([$jobs[0]], ['ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->send([$jobs[0], $foreign])->assertNotFound();
        DB::table('career_facts')->where('id', $this->ids['summary'])->delete();
        $this->from(route('jobs.index'))->send([$jobs[0]])->assertRedirect(route('jobs.index'));

        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('application_batches', 0);
    }

    public function test_one_failure_does_not_stop_the_others_and_is_tried_again_alone(): void
    {
        $batch = $this->batch($this->jobs(3));
        $failed = $this->next();
        $this->stop($failed, 'failed', 'ai_timeout');
        $this->finish($this->answer())->assertOk();
        $this->assertStates($batch, ['stopped', 'to_review', 'waiting']);

        // One that did not stop has nothing to repeat.
        $this->retry($batch, 1);
        $this->assertStates($batch, ['stopped', 'to_review', 'waiting']);

        $this->retry($batch, 0)->assertRedirect(route('batches.show', $batch));
        $this->retry($batch, 0);
        $this->assertStates($batch, ['waiting', 'to_review', 'waiting']);
        $this->assertDatabaseCount('helper_tasks', 3);
        $this->finish($this->answer(), attempt: 2)->assertOk();
        $this->assertStates($batch, ['to_review', 'to_review', 'waiting']);
    }

    public function test_only_what_has_not_started_can_be_cancelled(): void
    {
        $batch = $this->batch($this->jobs(4));
        $this->finish($this->answer())->assertOk();
        $running = $this->next();
        $other = $this->job();
        $this->post(route('applications.store', $other), ['language' => 'pt']);

        $this->post(route('batches.cancel', $batch))->assertRedirect(route('batches.show', $batch));
        $this->assertStates($batch, ['to_review', 'writing', 'cancelled', 'cancelled']);
        // What was asked for outside the batch goes on.
        $this->assertSame(HelperTaskState::Queued, Application::query()->where('job_posting_id', $other->id)->sole()->helperTask?->state);

        $this->callApi("tasks/{$running}/result", ['attempt' => 1, 'result' => $this->answer()])->assertOk();
        $this->retry($batch, 2);
        $this->assertStates($batch, ['to_review', 'to_review', 'waiting', 'cancelled']);
    }

    public function test_at_the_limit_of_the_plan_the_rest_waits_and_says_until_when(): void
    {
        $batch = $this->batch($this->jobs(4));
        $this->finish($this->answer())->assertOk();
        $this->stop($this->next(), 'queued', 'ai_limit', ['resumes_in' => 3600]);

        $this->askWith(self::READY)->assertExactJson(['task' => null]);
        $this->get(route('batches.show', $batch))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.state', 'to_review')
            ->where('items.1.state', 'waiting')->where('items.3.state', 'waiting')
            ->where('items.3.task.waits_for_ai', true)
            ->where('items.3.task.other_ai', 'codex')
            ->where('items.3.task.resumes_at', '2027-01-15T13:00:00.000000Z'));

        // Only when the person asks does the rest go to the other AI.
        $this->post(route('batches.ai', $batch), ['ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->post(route('batches.ai', $batch), ['ai' => 'codex'])->assertRedirect(route('batches.show', $batch));
        $this->assertSame(['claude' => 1, 'codex' => 3], HelperTask::query()->pluck('ai_provider')->countBy(fn ($ai) => $ai->value)->sortKeys()->all());
        $this->askWith(self::READY)->assertJsonPath('task.ai_provider', 'codex')->assertJsonPath('task.attempt', 2);
    }

    public function test_after_the_limit_the_batch_goes_on_by_itself(): void
    {
        $batch = $this->batch($this->jobs(2));
        $this->stop($this->next(), 'queued', 'ai_limit', ['resumes_in' => 3600]);
        $this->travel(61)->minutes();

        $this->finish($this->answer(), attempt: 2)->assertOk();
        $this->finish($this->answer())->assertOk();
        $this->assertStates($batch, ['to_review', 'to_review']);
    }

    public function test_each_decision_opens_the_next_finished_application(): void
    {
        $batch = $this->batch($this->jobs(6));

        foreach (range(1, 5) as $_) {
            $this->finish($this->answer())->assertOk();
        }
        [$one, $two, $three, $four, $five, $six] = $batch->items->map(fn (ApplicationBatchItem $item) => $item->application()->firstOrFail())->all();
        $at = fn (Application $application) => route('applications.show', [$application, 'batch' => $batch->id]);

        $this->post(route('batches.review', $batch))->assertRedirect($at($one));
        $this->get($at($one))->assertInertia(fn (Assert $page) => $page->where('review', ['batch' => $batch->id, 'remaining' => 5]));

        $this->post(route('applications.approve', $one), ['version' => 1, 'batch' => $batch->id])->assertRedirect($at($two));
        $this->post(route('batches.later', $batch), ['application' => $two->id])->assertRedirect($at($three));
        $this->discard($batch, $three)->assertRedirect($at($four));
        // The edited text still has to be approved, so it comes back.
        $this->edit($batch, $four, 1)->assertRedirect($at($five));
        $this->get($at($five))->assertInertia(fn (Assert $page) => $page->where('review.remaining', 1));
        // The round ends, even with one still in the queue.
        $this->post(route('applications.approve', $five), ['version' => 1, 'batch' => $batch->id])->assertRedirect(route('batches.show', $batch));

        $this->assertStates($batch, ['approved', 'to_review', 'discarded', 'to_review', 'approved', 'waiting']);
        $this->assertSame(
            [ApplicationState::Approved, ApplicationState::InReview, ApplicationState::Withdrawn, ApplicationState::InReview, ApplicationState::Approved, ApplicationState::Draft],
            array_map(fn (Application $application) => $application->refresh()->state, [$one, $two, $three, $four, $five, $six]),
        );

        // The next round has only what was put off.
        $this->post(route('batches.review', $batch))->assertRedirect($at($two));
        $this->post(route('applications.approve', $two), ['version' => 1, 'batch' => $batch->id])->assertRedirect($at($four));
        // The last one stays on the screen after an edit.
        $this->edit($batch, $four, 2)->assertRedirect($at($four));
        $this->post(route('applications.approve', $four), ['version' => 3, 'batch' => $batch->id])->assertRedirect(route('batches.show', $batch));
        $this->post(route('batches.review', $batch))->assertRedirect(route('batches.show', $batch));
    }

    public function test_a_refused_decision_stays_on_the_application(): void
    {
        $batch = $this->batch($this->jobs(2));
        $this->finish($this->answer())->assertOk();
        $this->finish($this->answer())->assertOk();
        $first = Application::query()->oldest('id')->firstOrFail();
        $at = route('applications.show', [$first, 'batch' => $batch->id]);

        $this->post(route('applications.approve', $first), ['version' => 2, 'batch' => $batch->id])->assertRedirect($at);
        $this->post(route('batches.discard', $batch), ['application' => $first->id, 'seen' => 0])->assertRedirect($at);
        $this->assertStates($batch, ['to_review', 'to_review']);

        // Asking for another version keeps the review open.
        $this->post(route('applications.again', [$first, 'batch' => $batch->id]), ['language' => 'pt'])->assertRedirect($at);
        $this->get($at)->assertInertia(fn (Assert $page) => $page->where('review.remaining', 1));
    }

    public function test_outside_a_batch_a_decision_stays_where_it_was(): void
    {
        $batch = $this->batch($this->jobs(2));
        $this->finish($this->answer())->assertOk();
        $this->finish($this->answer())->assertOk();
        $first = Application::query()->oldest('id')->firstOrFail();

        $this->get(route('applications.show', $first))->assertInertia(fn (Assert $page) => $page->where('review', null));
        $this->post(route('applications.approve', $first), ['version' => 1])->assertRedirect(route('applications.show', $first));

        // An application that is not in the batch cannot be decided there.
        $outside = $this->job();
        $this->post(route('applications.store', $outside), ['language' => 'pt']);
        $outside = Application::query()->where('job_posting_id', $outside->id)->sole();
        $this->get(route('applications.show', [$outside, 'batch' => $batch->id]))->assertNotFound();
        $this->post(route('batches.later', $batch), ['application' => $outside->id])->assertNotFound();
        $this->discard($batch, $outside)->assertNotFound();
        $this->assertSame(ApplicationState::Draft, $outside->refresh()->state);
    }

    public function test_the_applications_page_leads_back_to_unfinished_batches(): void
    {
        $batch = $this->batch($this->jobs(2));
        $this->finish($this->answer())->assertOk();
        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page
            ->has('batches', 1)
            ->where('batches.0.id', $batch->id)
            ->where('batches.0.counts', ['to_review' => 1, 'waiting' => 1]));

        $this->post(route('batches.cancel', $batch));
        $this->discard($batch, Application::query()->oldest('id')->firstOrFail());
        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page->where('batches', []));
    }

    public function test_nothing_approves_a_whole_batch(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => (string) $route->getName())->filter(fn (string $name) => str_contains($name, 'approve'));
        $this->assertSame(['applications.approve'], $routes->values()->all());
    }

    public function test_the_batch_of_another_person_stays_out_of_reach(): void
    {
        $batch = $this->batch($this->jobs(2));
        $this->finish($this->answer())->assertOk();
        $this->stop($this->next(), 'failed', 'ai_timeout');
        $application = Application::query()->oldest('id')->firstOrFail();
        $item = $batch->items->last();

        $this->actingAs($this->other);
        $this->get(route('batches.show', $batch))->assertNotFound();

        foreach (['review', 'later', 'discard', 'cancel', 'ai'] as $action) {
            $this->post(route("batches.{$action}", $batch), ['application' => $application->id, 'seen' => $application->lastChangeId(), 'ai' => 'codex'])->assertNotFound();
        }
        $this->post(route('batches.retry', [$batch, $item?->id]))->assertNotFound();
        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page->where('batches', []));

        auth()->logout();
        $this->post(route('batches.store'))->assertRedirect(route('login'));
        $this->get(route('batches.show', $batch))->assertRedirect(route('login'));

        $this->actingAs($this->user);
        $this->assertStates($batch, ['to_review', 'stopped']);
    }

    public function test_an_item_of_another_batch_is_not_retried(): void
    {
        $first = $this->batch($this->jobs(1));
        $this->stop($this->next(), 'failed', 'ai_timeout');
        $second = $this->batch($this->jobs(1));

        $this->post(route('batches.retry', [$second, $first->items->firstOrFail()->id]))->assertNotFound();
        $this->assertStates($first, ['stopped']);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function job(array $values = []): JobPosting
    {
        return JobPosting::create([
            'source' => 'text', 'title' => 'Vaga '.(JobPosting::query()->count() + 1), 'company' => 'Empresa '.Str::random(8),
            'description' => 'Procuramos uma pessoa para a equipa de produto, com gosto por código.', ...$values,
        ]);
    }

    /**
     * @return list<JobPosting>
     */
    private function jobs(int $count): array
    {
        return array_map(fn () => $this->job(), range(1, $count));
    }

    /**
     * @param  list<JobPosting>  $jobs
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function send(array $jobs, array $data = []): TestResponse
    {
        return $this->post(route('batches.store'), [
            'key' => (string) Str::uuid(), 'jobs' => array_map(fn (JobPosting $job) => $job->id, $jobs), ...$data,
        ]);
    }

    /**
     * @param  list<JobPosting>  $jobs
     * @param  array<string, mixed>  $data
     */
    private function batch(array $jobs, array $data = []): ApplicationBatch
    {
        $response = $this->send($jobs, $data);
        $batch = ApplicationBatch::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('batches.show', $batch));

        return $batch;
    }

    /**
     * @param  list<string>  $states
     */
    private function assertStates(ApplicationBatch $batch, array $states): void
    {
        $this->assertSame($states, $batch->items()->get()->map(fn (ApplicationBatchItem $item) => $item->state()->value)->all());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function stop(string $task, string $state, string $code, array $data = []): void
    {
        $this->callApi("tasks/{$task}/stop", ['attempt' => 1, 'state' => $state, 'error_code' => $code, ...$data])->assertOk();
    }

    /**
     * @return TestResponse<Response>
     */
    private function retry(ApplicationBatch $batch, int $index): TestResponse
    {
        return $this->post(route('batches.retry', [$batch, $batch->items()->get()[$index]->id]));
    }

    /**
     * @return TestResponse<Response>
     */
    private function discard(ApplicationBatch $batch, Application $application): TestResponse
    {
        return $this->post(route('batches.discard', $batch), ['application' => $application->id, 'seen' => $application->refresh()->lastChangeId()]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function edit(ApplicationBatch $batch, Application $application, int $version): TestResponse
    {
        $message = ['greeting' => 'Olá,', 'body' => 'Um texto meu.', 'closing' => 'Obrigada,', 'signature' => 'Ana'];

        return $this->post(route('applications.edit', $application), [
            'version' => $version, 'latest' => $version, 'batch' => $batch->id,
            'cv' => [
                'contact' => ['name' => 'Ana Exemplo', 'email' => 'ana@example.com', 'phone' => '', 'location' => 'Lisboa'],
                'summary' => "Resumo {$version}.",
                'experiences' => [], 'projects' => [], 'education' => [], 'skills' => [], 'languages' => [], 'certifications' => [],
            ],
            'letter' => $message,
            'email' => ['subject' => 'Candidatura', ...$message],
        ]);
    }

    /**
     * @param  array<string, string>  $ai
     * @return TestResponse<Response>
     */
    private function askWith(array $ai): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['ai'], 'versions' => ['tailor_application' => [2]], 'ai' => $ai]);
    }
}
