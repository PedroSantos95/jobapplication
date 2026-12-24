<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Enums\HelperCapability;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\HelperTaskTypes;
use App\Models\Application;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApplicationTestCase;
use Tests\Fixtures\ProbeTask;

class AiChoiceTest extends ApplicationTestCase
{
    private const array BOTH = ['claude' => 'ready', 'codex' => 'ready'];

    protected function setUp(): void
    {
        parent::setUp();
        app(HelperTaskTypes::class)->register(new ProbeTask(HelperCapability::Ai), new ProbeTask(HelperCapability::Browser));
        $this->getReady();
    }

    public function test_the_page_shows_how_each_ai_on_each_computer_is(): void
    {
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('helpers.0.ai_status', null)
            ->where('ai', ['default' => 'claude', 'statuses' => ['claude' => null, 'codex' => null]]));

        $this->report(['claude' => 'missing', 'codex' => 'signed_out', 'gemini' => 'ready', 'x' => 'y'])->assertOk();
        // The best of the computers that are on.
        [$second] = Helper::link('Fixo');
        $second->reportAi(['codex' => 'paused']);

        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('helpers.0.ai_status', ['codex' => 'paused'])
            ->where('helpers.1.ai_status', ['claude' => 'missing', 'codex' => 'signed_out'])
            ->where('ai.statuses', ['claude' => 'missing', 'codex' => 'paused']));

        // One that is off counts only while no other is on.
        $this->travel(3)->minutes();
        $this->report(['claude' => 'ready', 'codex' => 'missing']);
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('ai.statuses', ['claude' => 'ready', 'codex' => 'missing']));

        $this->report(['claude' => ['nested']])->assertUnprocessable();
        $this->report('ready')->assertUnprocessable();
    }

    public function test_new_tasks_use_the_default_the_person_chose(): void
    {
        $before = $this->add();

        $this->put(route('helpers.ai'), ['ai' => 'codex'])->assertRedirect(route('helpers.index'));
        $after = $this->add();

        $this->assertSame([AiProvider::Claude, AiProvider::Codex], [$this->fresh($before)->ai_provider, $after->ai_provider]);
        $this->assertNull(app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x'])->ai_provider);
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page->where('ai.default', 'codex'));

        foreach (['', 'gemini', null, ['codex']] as $wrong) {
            $this->put(route('helpers.ai'), ['ai' => $wrong])->assertSessionHasErrors('ai');
        }
        $this->assertDatabaseHas('users', ['id' => $this->user->id, 'ai_provider' => 'codex']);
        // Nobody else's changed.
        $this->assertDatabaseHas('users', ['id' => $this->other->id, 'ai_provider' => null]);
        $this->assertSame(AiProvider::Claude, $this->asUser($this->other, fn () => $this->add())->ai_provider);
    }

    public function test_one_request_can_use_another_ai(): void
    {
        $this->post(route('applications.store', $this->job), ['language' => 'pt', 'ai' => 'codex'])->assertRedirect();
        $application = Application::query()->sole();
        $this->assertSame(AiProvider::Codex, $application->helperTask?->ai_provider);

        app(HelperTaskQueue::class)->cancel($application->helperTask);
        $this->again($application);
        $this->assertSame(AiProvider::Claude, $application->refresh()->helperTask?->ai_provider);

        app(HelperTaskQueue::class)->cancel($application->helperTask);
        $this->post(route('applications.again', $application), ['language' => 'pt', 'ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->post(route('applications.again', $application), ['language' => 'pt', 'ai' => 'codex']);
        $this->assertSame(AiProvider::Codex, $application->refresh()->helperTask?->ai_provider);

        $this->post(route('career-imports.store'), ['text' => str_repeat('Programadora. ', 10), 'ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->post(route('career-imports.store'), ['text' => str_repeat('Programadora. ', 10), 'ai' => 'codex']);
        $this->assertSame(['claude', 'codex', 'codex', 'codex'], HelperTask::query()->pluck('ai_provider')->map->value->sort()->values()->all());
        $this->assertNull($this->user->refresh()->ai_provider);
    }

    public function test_a_helper_gets_only_tasks_for_an_ai_that_is_ready(): void
    {
        $codex = $this->add(AiProvider::Codex);
        $claude = $this->add(AiProvider::Claude);

        foreach (['paused', 'signed_out', 'missing'] as $status) {
            $this->report(['claude' => $status, 'codex' => $status])->assertExactJson(['task' => null]);
        }

        // A helper from before Codex only knows Claude.
        $this->callApi('tasks/next', ['capabilities' => ['ai'], 'versions' => ['ai_probe' => [1]]])->assertJsonPath('task.id', $claude->id);
        $this->report(['claude' => 'ready', 'codex' => 'signed_out'])->assertExactJson(['task' => null]);
        $this->report(self::BOTH)->assertJsonPath('task.id', $codex->id)->assertJsonPath('task.ai_provider', 'codex');
    }

    public function test_browser_work_goes_on_while_no_ai_is_ready(): void
    {
        $this->add();
        $browser = app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']);

        $this->callApi('tasks/next', [
            'capabilities' => ['browser'],
            'versions' => ['ai_probe' => [1], 'browser_probe' => [1]],
            'ai' => ['claude' => 'paused', 'codex' => 'missing'],
        ])->assertJsonPath('task.id', $browser->id)->assertJsonPath('task.ai_provider', null);
    }

    public function test_a_result_of_another_ai_is_refused(): void
    {
        $task = $this->add(AiProvider::Codex);
        $this->report(self::BOTH);
        $this->finishProbe($task, 'claude')->assertUnprocessable();
        $this->assertSame('invalid_result', $this->fresh($task)->error_code);

        $task = $this->add(AiProvider::Codex);
        $this->report(self::BOTH);
        $this->finishProbe($task, 'codex', 'gpt-falso')->assertOk();
        $this->assertSame([AiProvider::Codex, 'gpt-falso'], [$this->fresh($task)->ai_provider, $this->fresh($task)->ai_model]);
        $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tasks.0.ai_provider', 'codex')
            ->where('tasks.0.ai_model', 'gpt-falso')
            ->where('tasks.0.other_ai', null));
    }

    public function test_a_draft_written_by_codex_passes_the_same_checks_and_says_so(): void
    {
        $this->user->forceFill(['ai_provider' => AiProvider::Codex])->save();
        $this->prepare();
        $send = fn (array $answer, int $attempt) => $this->callApi('tasks/'.$this->reportFor('tailor_application', [2]).'/result', [
            'attempt' => $attempt, 'result' => $answer, 'provider' => 'codex', 'model' => 'gpt-falso',
        ]);

        $invented = $this->answer();
        $invented['cv']['skills'][0]['fact_id'] = 'inventado';
        $send($invented, 1)->assertUnprocessable();
        $this->assertDatabaseCount('application_drafts', 0);

        $task = Application::query()->sole()->helperTask;
        $this->assertNotNull($task);
        app(HelperTaskQueue::class)->retry($task);
        $send($this->answer(), 2)->assertOk();
        $this->assertDatabaseHas('application_drafts', ['provider' => 'codex', 'model' => 'gpt-falso']);
    }

    /**
     * @param  array{string, string}|null  $stop  How the helper gave it up, or null while it waits in the queue
     */
    #[DataProvider('changes')]
    public function test_the_person_can_give_a_task_to_the_other_ai(?array $stop): void
    {
        $task = $this->add(AiProvider::Codex);

        if ($stop !== null) {
            $this->report(self::BOTH)->assertJsonPath('task.id', $task->id);
            $this->callApi("tasks/{$task->id}/stop", ['attempt' => 1, 'state' => $stop[0], 'error_code' => $stop[1]])->assertOk();
        }

        // By itself nothing goes to Claude.
        $this->report(['claude' => 'ready', 'codex' => 'paused'])->assertExactJson(['task' => null]);
        $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tasks.0.waits_for_ai', in_array($stop, [null, ['queued', 'ai_limit']], true))
            ->where('tasks.0.other_ai', 'claude'));

        $this->from(route('helper-tasks.index'))->post(route('helper-tasks.ai', $task), ['ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->from(route('career-imports.show'))->post(route('helper-tasks.ai', $task), ['ai' => 'claude'])->assertRedirect(route('career-imports.show'));

        $this->report(['claude' => 'ready', 'codex' => 'paused'])->assertJsonPath('task.id', $task->id)->assertJsonPath('task.ai_provider', 'claude');
        // Only this task changed, not the default.
        $this->assertNull($this->user->refresh()->ai_provider);
    }

    /**
     * @return array<string, array{array{string, string}|null}>
     */
    public static function changes(): array
    {
        return [
            'queued' => [null],
            'at the limit' => [['queued', 'ai_limit']],
            'signed out' => [['waiting_for_user', 'ai_signed_out']],
            'too slow' => [['failed', 'ai_timeout']],
        ];
    }

    public function test_after_a_limit_every_task_of_that_ai_waits_until_it_resets(): void
    {
        $first = $this->add();
        $second = $this->add();
        $codex = $this->add(AiProvider::Codex);
        $this->report(self::BOTH)->assertJsonPath('task.id', $first->id);
        // An older helper asks for the person instead.
        $this->stopAtLimit($first, 1, ['resumes_in' => 7200, 'state' => 'waiting_for_user'])->assertOk()->assertJsonPath('state', 'queued');

        // The other AI goes on, and nothing changes to it by itself.
        $this->report(self::BOTH)->assertJsonPath('task.id', $codex->id);
        $this->finishProbe($codex, 'codex')->assertOk();
        $this->report(self::BOTH)->assertExactJson(['task' => null]);
        $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tasks.1.id', $second->id)
            ->where('tasks.1.waits_for_ai', true)
            ->where('tasks.1.other_ai', 'codex')
            ->where('tasks.1.resumes_at', '2027-01-15T14:00:00.000000Z')
            ->where('tasks.1.resume_is_guess', false));
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page->where('ai.statuses', ['claude' => 'paused', 'codex' => 'ready']));

        $this->travelTo('2027-01-15 13:59:59');
        $this->report(self::BOTH)->assertExactJson(['task' => null]);
        $this->travelTo('2027-01-15 14:00:01');
        $this->report(self::BOTH)->assertJsonPath('task.id', $first->id)->assertJsonPath('task.attempt', 2);
    }

    public function test_the_new_ai_is_not_blamed_for_the_limit_of_the_old_one(): void
    {
        $task = $this->add();
        $codex = $this->add(AiProvider::Codex);
        $this->report(self::BOTH);
        $this->stopAtLimit($task, 1, ['resumes_in' => 7200])->assertOk();
        $change = fn (string $ai) => $this->post(route('helper-tasks.ai', $task), ['ai' => $ai])->assertSessionHasNoErrors();
        $shows = fn (?string $code, string $ai, ?string $resumes) => $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tasks.1.id', $task->id)
            ->where('tasks.1.state', 'queued')
            ->where('tasks.1.error_code', $code)
            ->where('tasks.1.ai_provider', $ai)
            ->where('tasks.1.resumes_at', $resumes));

        // The same AI did reach its limit.
        $change('claude');
        $shows('ai_limit', 'claude', '2027-01-15T14:00:00.000000Z');

        $change('codex');
        $shows(null, 'codex', null);

        // Once the new one reaches its own limit, that is explained.
        $this->report(self::BOTH)->assertJsonPath('task.id', $task->id);
        $this->stopAtLimit($task, 2, ['resumes_in' => 3600])->assertOk();
        $shows('ai_limit', 'codex', '2027-01-15T13:00:00.000000Z');
        $change('claude');
        $shows(null, 'claude', '2027-01-15T14:00:00.000000Z');
        $this->assertSame(AiProvider::Codex, $this->fresh($codex)->ai_provider);
    }

    public function test_what_happened_to_the_computer_stays_true_with_another_ai(): void
    {
        $task = $this->add();
        $this->report(self::BOTH)->assertJsonPath('task.id', $task->id);
        app(HelperTaskQueue::class)->releaseHeldBy(Helper::query()->sole());

        $this->post(route('helper-tasks.ai', $task), ['ai' => 'codex']);

        $this->assertSame(['helper_removed', AiProvider::Codex], [$this->fresh($task)->error_code, $this->fresh($task)->ai_provider]);
    }

    public function test_an_unknown_limit_is_tried_again_later_and_uses_up_no_task(): void
    {
        $task = $this->add();

        // More times than a task may be tried.
        foreach (range(1, 5) as $attempt) {
            $this->report(self::BOTH)->assertJsonPath('task.id', $task->id)->assertJsonPath('task.attempt', $attempt);
            $this->stopAtLimit($task, $attempt)->assertOk()->assertJsonPath('state', 'queued');
            $this->report(self::BOTH)->assertExactJson(['task' => null]);
            $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
                ->where('tasks.0.resumes_at', now()->addMinutes(30)->toJSON())->where('tasks.0.resume_is_guess', true));
            $this->travel(31)->minutes();
        }

        $this->assertDatabaseCount('ai_pauses', 1);
        $this->report(self::BOTH);
        $this->finishProbe($task, 'claude', attempt: 6)->assertOk();
    }

    public function test_only_the_person_can_end_a_limit_early(): void
    {
        $task = $this->add();
        $this->report(self::BOTH);
        $this->stopAtLimit($task, 1, ['resumes_in' => 40 * 86400])->assertUnprocessable();
        $this->stopAtLimit($task, 1, ['resumes_in' => 86400])->assertOk();

        $this->actingAs($this->other)->from(route('jobs.index'))->post(route('helpers.ai.resume'), ['ai' => 'claude'])->assertRedirect(route('jobs.index'));
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page->where('ai.statuses.claude', null));
        $this->actingAs($this->user);
        $this->report(self::BOTH)->assertExactJson(['task' => null]);

        $this->post(route('helpers.ai.resume'), ['ai' => 'gemini'])->assertSessionHasErrors('ai');
        $this->post(route('helpers.ai.resume'), ['ai' => 'claude'])->assertRedirect();
        $this->report(self::BOTH)->assertJsonPath('task.id', $task->id);
    }

    public function test_running_finished_and_browser_tasks_keep_their_ai(): void
    {
        $task = $this->add();
        $this->report(self::BOTH);
        $this->post(route('helper-tasks.ai', $task), ['ai' => 'codex']);
        $this->assertSame(['running', AiProvider::Claude], [$this->fresh($task)->state->value, $this->fresh($task)->ai_provider]);

        $this->finishProbe($task, 'claude');
        $this->post(route('helper-tasks.ai', $task), ['ai' => 'codex']);
        $this->assertSame(['succeeded', AiProvider::Claude], [$this->fresh($task)->state->value, $this->fresh($task)->ai_provider]);

        $browser = app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']);
        $this->post(route('helper-tasks.ai', $browser), ['ai' => 'codex']);
        $this->assertNull($this->fresh($browser)->ai_provider);
    }

    public function test_the_task_and_computers_of_another_person_stay_out_of_reach(): void
    {
        $task = $this->add(AiProvider::Codex);
        $this->report(self::BOTH);

        $this->actingAs($this->other)->post(route('helper-tasks.ai', $task), ['ai' => 'claude'])->assertNotFound();
        $this->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->where('helpers', [])
            ->where('ai.statuses', ['claude' => null, 'codex' => null]));

        auth()->logout();
        $this->put(route('helpers.ai'), ['ai' => 'codex'])->assertRedirect(route('login'));
        $this->post(route('helper-tasks.ai', $task), ['ai' => 'claude'])->assertRedirect(route('login'));
        $this->assertDatabaseHas('helper_tasks', ['id' => $task->id, 'ai_provider' => 'codex']);
    }

    public function test_tasks_from_before_the_choice_belong_to_claude(): void
    {
        $task = $this->add();
        DB::table('helper_tasks')->where('id', $task->id)->update(['ai_provider' => null]);
        $browser = app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']);
        $migration = require database_path('migrations/2026_12_24_160000_add_ai_choice.php');

        $migration->down();
        $migration->up();

        $this->assertSame(AiProvider::Claude, $this->fresh($task)->ai_provider);
        $this->assertNull($this->fresh($browser)->ai_provider);
    }

    private function add(?AiProvider $ai = null): HelperTask
    {
        return app(HelperTaskQueue::class)->add('ai_probe', ['text' => 'x'], $ai);
    }

    /**
     * Ask for a task as a helper that says how its AIs are.
     *
     * @return TestResponse<Response>
     */
    private function report(mixed $ai): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['ai'], 'versions' => ['ai_probe' => [1]], 'ai' => $ai]);
    }

    /**
     * @param  list<int>  $versions
     */
    private function reportFor(string $type, array $versions): string
    {
        return $this->callApi('tasks/next', ['capabilities' => ['ai'], 'versions' => [$type => $versions], 'ai' => ['codex' => 'ready']])->json('task.id');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function stopAtLimit(HelperTask $task, int $attempt, array $data = []): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/stop", ['attempt' => $attempt, 'state' => 'queued', 'error_code' => 'ai_limit', ...$data]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function finishProbe(HelperTask $task, string $provider, ?string $model = null, int $attempt = 1): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/result", ['attempt' => $attempt, 'result' => ['text' => 'x'], 'provider' => $provider, 'model' => $model]);
    }

    private function fresh(HelperTask $task): HelperTask
    {
        return HelperTask::query()->findOrFail($task->id);
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function asUser(User $user, \Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }
}
