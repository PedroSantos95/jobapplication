<?php

namespace Tests\Feature;

use App\Enums\HelperCapability;
use App\Enums\HelperTaskExecutor;
use App\Enums\HelperTaskState;
use App\Exceptions\HelperTaskNotAllowed;
use App\Exceptions\InvalidHelperTaskResult;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\HelperTaskTypes;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\ProbeTask;
use Tests\TestCase;

class HelperTaskTest extends TestCase
{
    use RefreshDatabase;

    private const array INPUT = ['text' => 'segredo-de-entrada'];

    private const array RESULT = ['text' => 'segredo-de-saida'];

    private User $user;

    private User $other;

    private ProbeTask $ai;

    private ProbeTask $browser;

    private Helper $helper;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->ai = new ProbeTask(HelperCapability::Ai);
        $this->browser = new ProbeTask(HelperCapability::Browser);
        app(HelperTaskTypes::class)->register($this->ai, $this->browser);
        [$this->helper, $this->token] = $this->link($this->user);
    }

    public function test_only_the_documented_changes_are_possible(): void
    {
        $documented = [
            'queued' => ['running', 'cancelled'],
            'running' => ['queued', 'waiting_for_user', 'succeeded', 'failed', 'cancelled'],
            'waiting_for_user' => ['queued', 'cancelled'],
            'succeeded' => [],
            'failed' => ['queued'],
            'cancelled' => [],
        ];

        foreach (HelperTaskState::cases() as $from) {
            foreach (HelperTaskState::cases() as $to) {
                $this->assertSame(in_array($to->value, $documented[$from->value], true), $from->canBecome($to), "{$from->value} to {$to->value}");
            }
        }
    }

    public function test_a_task_cannot_be_changed_outside_the_queue(): void
    {
        $task = $this->add();

        $this->expectException(LogicException::class);
        $this->as($this->user, fn () => $task->forceFill(['state' => 'succeeded'])->save());
    }

    public function test_a_task_goes_from_queued_to_succeeded(): void
    {
        $task = $this->add();
        $this->assertState('queued', $task);

        $this->next()->assertOk()->assertExactJson(['task' => [
            'id' => $task->id,
            'type' => 'ai_probe',
            'version' => 1,
            'capability' => 'ai',
            'ai_provider' => 'claude',
            'attempt' => 1,
            'input' => self::INPUT,
            'lease_seconds' => 120,
            'lease_expires_at' => '2027-01-15T12:02:00.000000Z',
            'linkedin_enabled' => false,
        ]]);
        $this->assertState('running', $task);
        $this->next()->assertExactJson(['task' => null]);

        $this->finish($task)->assertOk()->assertExactJson(['state' => 'succeeded', 'error_code' => null]);
        $this->assertState('succeeded', $task);
        $this->assertSame([self::RESULT], $this->ai->applied);
        $this->assertSame('segredo-de-saida', $this->fresh($task)->result?->text);
    }

    public function test_the_ai_check_runs_with_the_shared_schemas(): void
    {
        $task = $this->as($this->user, fn () => app(HelperTaskQueue::class)->add('ai_check', ['prompt' => 'Diga olá.']));

        $this->next(['versions' => ['ai_check' => [1]]])->assertJsonPath('task.input.prompt', 'Diga olá.');
        $this->finish($task, ['answer' => 'Olá.'])->assertOk();
        $this->assertState('succeeded', $task);
    }

    public function test_every_registered_type_has_schemas_for_its_version(): void
    {
        foreach (app(HelperTaskTypes::class)->all() as $type) {
            // Neither accepts a list, and a missing schema throws.
            $this->assertFalse($type->accepts('input', $type->version(), []));
            $this->assertFalse($type->accepts('result', $type->version(), []));
        }
    }

    public function test_an_input_that_does_not_fit_is_refused_without_quoting_it(): void
    {
        try {
            $this->add(input: ['texto' => 'segredo-de-entrada']);
            $this->fail('The input was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('segredo', $exception->getMessage());
        }

        $this->assertDatabaseCount('helper_tasks', 0);
    }

    public function test_a_helper_only_gets_what_it_can_do(): void
    {
        $this->ai->version = 2;
        $second = $this->add();
        $this->ai->version = 1;
        $browser = $this->add('browser_probe');

        foreach ([
            ['capabilities' => []],
            ['capabilities' => ['teleport']],
            ['versions' => []],
            ['versions' => ['ai_probe' => []]],
            // Knows only version 1, and has no browser ready.
            ['versions' => ['ai_probe' => [1], 'browser_probe' => [1]]],
            ['capabilities' => ['browser'], 'versions' => ['ai_probe' => [2]]],
        ] as $request) {
            $this->next($request)->assertOk()->assertExactJson(['task' => null]);
        }

        $this->next(['versions' => ['ai_probe' => [1, 2]]])->assertJsonPath('task.id', $second->id)->assertJsonPath('task.version', 2);
        $this->next(['capabilities' => ['ai', 'browser']])->assertJsonPath('task.id', $browser->id);
    }

    public function test_a_malformed_request_changes_nothing(): void
    {
        $task = $this->add();

        $this->next(['capabilities' => 'ai'])->assertUnprocessable();
        $this->next(['versions' => ['ai_probe' => 1]])->assertUnprocessable();
        $this->assertState('queued', $task);

        $this->next();
        $this->callApi("tasks/{$task->id}/result", ['attempt' => 1])->assertUnprocessable();
        $this->callApi("tasks/{$task->id}/result", ['result' => self::RESULT])->assertUnprocessable();
        $this->callApi("tasks/{$task->id}/renew")->assertUnprocessable();
        $this->stop($task, state: 'succeeded')->assertUnprocessable();
        $this->stop($task, code: 'Não consegui ler segredo-de-entrada')->assertUnprocessable();
        $this->assertState('running', $task);
    }

    public function test_a_task_kept_for_the_server_is_not_given_to_a_helper(): void
    {
        $task = $this->add();
        DB::table('helper_tasks')->where('id', $task->id)->update(['executor' => HelperTaskExecutor::Server->value]);

        $this->next()->assertExactJson(['task' => null]);
    }

    public function test_two_helpers_asking_at_once_never_get_the_same_task(): void
    {
        $task = $this->add();
        [$rival] = $this->link($this->user);
        $taken = null;
        $raced = false;

        // The rival takes the task after this helper read it, before it writes.
        HelperTask::retrieved(function () use ($rival, &$taken, &$raced): void {
            if (! $raced) {
                $raced = true;
                $taken = app(HelperTaskQueue::class)->claim($rival, [HelperCapability::Ai], ['ai_probe' => [1]]);
            }
        });

        $this->next()->assertExactJson(['task' => null]);

        $this->assertSame($task->id, $taken?->id);
        $this->assertSame($rival->id, $this->fresh($task)->helper_id);
        $this->assertSame(1, $this->fresh($task)->attempts);
    }

    public function test_a_renewed_lease_lasts_and_an_expired_one_cannot_be_renewed(): void
    {
        $task = $this->add();
        $this->next();

        $this->travel(100)->seconds();
        $this->renew($task)->assertOk()->assertExactJson([
            'lease_seconds' => 120,
            'lease_expires_at' => '2027-01-15T12:03:40.000000Z',
            'linkedin_enabled' => false,
        ]);

        $this->travel(100)->seconds();
        $this->next()->assertExactJson(['task' => null]);
        $this->assertState('running', $task);

        $this->travel(20)->seconds();
        $this->renew($task)->assertConflict();
    }

    public function test_a_lost_helper_gives_the_task_back_up_to_the_limit(): void
    {
        $task = $this->add();

        foreach ([1, 2, 3] as $attempt) {
            $this->next()->assertJsonPath('task.attempt', $attempt);
            $this->travel(121)->seconds();
        }

        $this->next()->assertExactJson(['task' => null]);
        $this->assertState('failed', $task, 'helper_lost');

        // The person may ask for as many again.
        $this->actingAs($this->user)->post(route('helper-tasks.retry', $task))->assertRedirect(route('helper-tasks.index'));
        $this->assertState('queued', $task);
        $this->next()->assertJsonPath('task.attempt', 4);
        $this->assertSame(6, $this->fresh($task)->max_attempts);
    }

    public function test_the_schedule_takes_back_expired_tasks_of_everybody(): void
    {
        $own = $this->add();
        $this->next();
        [, $otherToken] = $this->link($this->other);
        $others = $this->add(user: $this->other);
        $this->next(token: $otherToken);

        $this->travel(121)->seconds();
        $this->artisan('helper-tasks:tidy')->assertSuccessful();

        $this->assertState('queued', $own, 'helper_lost');
        $this->assertState('queued', $others, 'helper_lost');
    }

    public function test_a_late_result_is_refused(): void
    {
        $task = $this->add();
        $this->next();
        $this->travel(120)->seconds();

        $this->finish($task)->assertConflict();

        // Also when the same helper has the task again.
        $this->next()->assertJsonPath('task.attempt', 2);
        $this->finish($task, attempt: 1)->assertConflict()->assertJsonPath('state', 'running');
        $this->assertSame([], $this->ai->applied);

        $this->finish($task, attempt: 2)->assertOk();
    }

    public function test_the_same_result_twice_counts_once(): void
    {
        $task = $this->add();
        $this->next();

        $this->finish($task)->assertOk();
        $this->finish($task)->assertOk()->assertJsonPath('state', 'succeeded');
        $this->finish($task, ['text' => 'outro'])->assertConflict();

        $this->assertSame([self::RESULT], $this->ai->applied);
        $this->assertSame('segredo-de-saida', $this->fresh($task)->result?->text);
    }

    public function test_two_equal_results_at_once_count_once(): void
    {
        $task = $this->add();
        $this->next();
        $raced = false;

        HelperTask::retrieved(function () use ($task, &$raced): void {
            if (! $raced) {
                $raced = true;
                $copy = HelperTask::query()->findOrFail($task->id);
                app(HelperTaskQueue::class)->complete($copy, $this->helper, 1, (object) self::RESULT);
            }
        });

        $this->finish($task)->assertOk();
        $this->assertCount(1, $this->ai->applied);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function wrongResults(): array
    {
        return [
            'missing field' => [['other' => 'x']],
            'extra field' => [['text' => 'x', 'extra' => 1]],
            'wrong type' => [['text' => 5]],
            'list instead of object' => [[]],
            'null' => [null],
            'text' => ['x'],
        ];
    }

    #[DataProvider('wrongResults')]
    public function test_a_result_with_the_wrong_shape_fails_the_task_and_nothing_else(mixed $result): void
    {
        $task = $this->add();
        $this->next();

        $this->finish($task, $result)->assertUnprocessable()->assertExactJson(['state' => 'failed', 'error_code' => 'invalid_result']);

        $this->assertState('failed', $task, 'invalid_result');
        $this->assertNull($this->fresh($task)->result);
        $this->assertSame([], $this->ai->applied);
    }

    public function test_a_result_is_kept_exactly_as_sent(): void
    {
        $task = $this->add();
        $this->next();

        $this->finish($task, ['text' => ' ', 'more' => (object) []])->assertOk();

        $this->assertSame('{"text":" ","more":{}}', json_encode($this->fresh($task)->result));
    }

    public function test_a_result_its_action_refuses_undoes_everything(): void
    {
        $task = $this->add();
        $this->next();
        $this->ai->then = function (): void {
            User::factory()->create(['email' => 'meio@example.com']);

            throw new InvalidHelperTaskResult;
        };

        $this->finish($task)->assertUnprocessable();

        $this->assertState('failed', $task, 'invalid_result');
        $this->assertNull($this->fresh($task)->result);
        $this->assertDatabaseMissing('users', ['email' => 'meio@example.com']);
    }

    public function test_a_broken_action_can_be_sent_again(): void
    {
        $task = $this->add();
        $this->next();
        $this->ai->then = fn () => throw new RuntimeException('segredo-de-saida');

        $this->finish($task)->assertServerError();
        $this->assertState('running', $task);

        $this->ai->then = null;
        $this->finish($task)->assertOk();
    }

    public function test_a_browser_task_that_may_have_submitted_waits_for_the_person(): void
    {
        $task = $this->add('browser_probe');
        $this->next(['capabilities' => ['browser']]);
        $this->submission($task)->assertOk()->assertJsonPath('lease_seconds', 120);

        $this->travel(121)->seconds();
        $this->next(['capabilities' => ['browser']])->assertExactJson(['task' => null]);
        $this->assertState('waiting_for_user', $task, 'may_have_submitted');
        $this->finish($task)->assertConflict();

        // The person must say they checked.
        $this->actingAs($this->user)->post(route('helper-tasks.retry', $task));
        $this->assertState('waiting_for_user', $task, 'may_have_submitted');
        $this->actingAs($this->user)->post(route('helper-tasks.retry', $task), ['confirmed' => true]);
        $this->assertState('queued', $task);
        $this->assertFalse($this->fresh($task)->mayHaveSubmitted());
    }

    public function test_a_helper_cannot_send_a_submitted_task_back_to_the_queue(): void
    {
        foreach (['queued', 'failed'] as $state) {
            $task = $this->add('browser_probe');
            $this->next(['capabilities' => ['browser']]);
            $this->submission($task)->assertOk();

            $this->stop($task, state: $state)->assertOk()->assertJsonPath('state', 'waiting_for_user');
            $this->assertState('waiting_for_user', $task, 'may_have_submitted');
        }
    }

    public function test_a_browser_task_that_submitted_nothing_returns_to_the_queue(): void
    {
        $task = $this->add('browser_probe');
        $this->next(['capabilities' => ['browser']]);
        $this->travel(121)->seconds();

        $this->next(['capabilities' => ['browser']])->assertJsonPath('task.id', $task->id)->assertJsonPath('task.attempt', 2);
    }

    public function test_nothing_may_be_submitted_without_holding_the_task(): void
    {
        $task = $this->add('browser_probe');
        $this->submission($task)->assertConflict();
        $this->next(['capabilities' => ['browser']]);
        $this->travel(120)->seconds();
        $this->submission($task)->assertConflict();
        $this->assertFalse($this->fresh($task)->mayHaveSubmitted());

        // An AI task never submits anything.
        $ai = $this->add();
        $this->next();
        $this->submission($ai)->assertConflict();
    }

    public function test_a_helper_can_give_a_task_up(): void
    {
        foreach (['queued', 'failed', 'waiting_for_user'] as $state) {
            $task = $this->add();
            $this->next();
            $this->stop($task, state: $state)->assertOk()->assertExactJson(['state' => $state, 'error_code' => 'signed_out']);
            $this->assertState($state, $task, 'signed_out');
            $this->stop($task, state: $state)->assertConflict();
            $this->as($this->user, fn () => app(HelperTaskQueue::class)->cancel($this->fresh($task)->refresh()));
        }
    }

    public function test_giving_up_the_last_attempt_fails_the_task(): void
    {
        config(['helper.max_attempts' => 1]);
        $task = $this->add();
        $this->next();

        $this->stop($task, state: 'queued')->assertOk()->assertJsonPath('state', 'failed');
    }

    public function test_the_person_can_cancel_and_the_helper_finds_out(): void
    {
        $task = $this->add();
        $this->next();

        $this->actingAs($this->user)->post(route('helper-tasks.cancel', $task))->assertRedirect(route('helper-tasks.index'));

        $this->assertState('cancelled', $task);
        $this->renew($task)->assertConflict()->assertExactJson(['state' => 'cancelled', 'error_code' => null]);
        $this->finish($task)->assertConflict();
        $this->stop($task)->assertConflict();
        $this->assertSame([], $this->ai->applied);

        // Cancelled is final.
        $this->post(route('helper-tasks.retry', $task));
        $this->assertState('cancelled', $task);
    }

    public function test_finished_or_running_tasks_are_not_restarted(): void
    {
        $task = $this->add();
        $this->next();
        $this->actingAs($this->user)->post(route('helper-tasks.retry', $task));
        $this->assertState('running', $task);

        $this->finish($task)->assertOk();
        $this->post(route('helper-tasks.retry', $task));
        $this->post(route('helper-tasks.cancel', $task));
        $this->assertState('succeeded', $task);
    }

    public function test_a_type_that_is_switched_off_is_refused_everywhere(): void
    {
        $queued = $this->add('browser_probe');
        $running = $this->add('browser_probe');
        $this->next(['capabilities' => ['browser']])->assertJsonPath('task.id', $queued->id);
        [$running, $queued] = [$queued, $running];

        $this->browser->allowed = false;

        $this->next(['capabilities' => ['browser']])->assertExactJson(['task' => null]);
        $this->assertState('cancelled', $queued, 'not_allowed');
        $this->submission($running)->assertConflict();
        $this->assertState('cancelled', $running, 'not_allowed');
        $this->assertFalse($this->fresh($running)->mayHaveSubmitted());

        $this->expectException(HelperTaskNotAllowed::class);
        $this->add('browser_probe');
    }

    public function test_renewing_stops_a_task_that_was_switched_off(): void
    {
        $task = $this->add();
        $this->next();
        $this->ai->allowed = false;

        $this->renew($task)->assertConflict()->assertExactJson(['state' => 'cancelled', 'error_code' => 'not_allowed']);
    }

    public function test_a_switched_off_task_cannot_be_retried(): void
    {
        $task = $this->add();
        $this->next();
        $this->stop($task, state: 'failed');
        $this->ai->allowed = false;

        $this->actingAs($this->user)->post(route('helper-tasks.retry', $task))->assertRedirect();
        $this->assertState('failed', $task, 'signed_out');
    }

    public function test_the_tasks_of_another_person_do_not_exist(): void
    {
        $task = $this->add();
        $this->next();
        [, $otherToken] = $this->link($this->other);
        $waiting = $this->add();

        $this->next(token: $otherToken)->assertExactJson(['task' => null]);
        foreach (['renew', 'submission', 'result', 'stop'] as $action) {
            $this->callApi("tasks/{$task->id}/{$action}", [
                'attempt' => 1, 'result' => self::RESULT, 'state' => 'failed', 'error_code' => 'x',
            ], $otherToken)->assertNotFound();
        }

        $this->actingAs($this->other);
        $this->post(route('helper-tasks.cancel', $task))->assertNotFound();
        $this->post(route('helper-tasks.retry', $task))->assertNotFound();
        $this->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page->where('tasks', []));

        $this->assertState('running', $task);
        $this->assertState('queued', $waiting);
    }

    public function test_another_helper_of_the_same_person_cannot_finish_the_task(): void
    {
        $task = $this->add();
        $this->next();
        [, $second] = $this->link($this->user);

        $this->finish($task, token: $second)->assertConflict();
        $this->renew($task, $second)->assertConflict();
        $this->assertState('running', $task);
    }

    public function test_the_api_needs_the_token_of_a_linked_helper(): void
    {
        $this->next(token: '')->assertUnauthorized();
        $this->next(token: 'errado')->assertUnauthorized();
        $this->next(token: $this->helper->token_hash)->assertUnauthorized();

        $this->as($this->user, fn () => $this->helper->delete());
        $this->next()->assertUnauthorized();
    }

    public function test_a_session_does_not_open_the_api_and_a_token_opens_nothing_else(): void
    {
        $this->actingAs($this->user)->postJson('api/helper/v1/tasks/next')->assertUnauthorized();
        auth()->logout();

        foreach (['helper-tasks.index', 'dashboard', 'career-profile.show'] as $page) {
            $this->withToken($this->token)->getJson(route($page))->assertUnauthorized();
        }
    }

    public function test_the_helper_of_a_person_off_the_allow_list_is_refused(): void
    {
        $this->allowOnly($this->other->email);

        $this->next()->assertForbidden();
    }

    public function test_the_page_shows_the_state_and_no_personal_data(): void
    {
        $task = $this->add();
        $this->next();
        $this->travel(121)->seconds();

        $response = $this->actingAs($this->user)->get(route('helper-tasks.index'))->assertOk();
        $response->assertDontSee('segredo')->assertInertia(fn (Assert $page) => $page
            ->component('helper/Tasks')
            ->has('tasks', 1)
            ->where('tasks.0', [
                'id' => $task->id,
                'type' => 'ai_probe',
                // Its helper is gone, so it is no longer shown as running.
                'state' => 'queued',
                'error_code' => 'helper_lost',
                'attempts' => 1,
                'max_attempts' => 3,
                'created_at' => '2027-01-15T12:00:00.000000Z',
                'finished_at' => null,
                'ai_provider' => 'claude',
                'ai_model' => null,
                // No computer said how its AIs are.
                'waits_for_ai' => false,
                'other_ai' => null, 'resumes_at' => null, 'resume_is_guess' => false,
                'may_have_submitted' => false,
                'can_retry' => false,
                'can_cancel' => true,
            ]));
    }

    public function test_old_data_is_deleted(): void
    {
        $done = $this->add();
        $this->next();
        $this->finish($done)->assertOk();
        $failed = $this->add();
        $this->next();
        $this->stop($failed, state: 'failed');
        $queued = $this->add();

        $this->travel(13)->days();
        $this->artisan('helper-tasks:tidy');
        $this->assertNotNull($this->fresh($done)->input);
        $this->assertState('queued', $queued);

        $this->travel(1)->days();
        $this->artisan('helper-tasks:tidy');

        foreach ([$done, $failed, $queued] as $task) {
            $this->assertDatabaseHas('helper_tasks', ['id' => $task->id, 'input' => null, 'result' => null]);
        }
        $this->assertState('succeeded', $done);
        $this->assertState('cancelled', $queued, 'expired');

        // Without its input a task cannot run again.
        $this->assertFalse($this->fresh($failed)->canRetry());
        $this->actingAs($this->user)->post(route('helper-tasks.retry', $failed));
        $this->assertState('failed', $failed, 'signed_out');
    }

    public function test_personal_data_stays_out_of_the_logs_and_is_encrypted(): void
    {
        $logged = '';
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged .= $event->message.($event->context['exception'] ?? '');
        });
        $queries = '';
        DB::listen(function ($query) use (&$queries): void {
            $queries .= $query->toRawSql();
        });

        $task = $this->add();
        $this->next();
        $this->ai->then = fn () => throw new RuntimeException('Failed on segredo-de-saida');
        $this->finish($task)->assertServerError()->assertDontSee('segredo');
        $this->finish($task, ['wrong' => 'segredo-de-saida'])->assertUnprocessable()->assertDontSee('segredo');

        $this->assertStringContainsString("Applying the result of helper task {$task->id}", $logged);
        $this->assertStringNotContainsString('segredo', $logged);
        $this->assertStringContainsString('insert into "helper_tasks"', $queries);
        $this->assertStringNotContainsString('segredo', $queries);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function add(string $type = 'ai_probe', array $input = self::INPUT, ?User $user = null): HelperTask
    {
        return $this->as($user ?? $this->user, fn () => app(HelperTaskQueue::class)->add($type, $input));
    }

    /**
     * @return array{Helper, string}
     */
    private function link(User $user): array
    {
        return $this->as($user, fn () => Helper::link('Portátil'));
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function as(User $user, \Closure $callback): mixed
    {
        return app(CurrentUser::class)->run($user, $callback);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return TestResponse<Response>
     */
    private function next(array $request = [], ?string $token = null): TestResponse
    {
        return $this->callApi('tasks/next', [
            'capabilities' => ['ai'],
            'versions' => ['ai_probe' => [1], 'browser_probe' => [1]],
            ...$request,
        ], $token);
    }

    private function finish(HelperTask $task, mixed $result = self::RESULT, int $attempt = 1, ?string $token = null): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/result", ['attempt' => $attempt, 'result' => $result], $token);
    }

    private function renew(HelperTask $task, ?string $token = null): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/renew", ['attempt' => 1], $token);
    }

    private function submission(HelperTask $task): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/submission", ['attempt' => 1]);
    }

    private function stop(HelperTask $task, string $state = 'queued', string $code = 'signed_out'): TestResponse
    {
        return $this->callApi("tasks/{$task->id}/stop", ['attempt' => 1, 'state' => $state, 'error_code' => $code]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function callApi(string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson("api/helper/v1/{$path}", $data);
    }

    private function fresh(HelperTask $task): HelperTask
    {
        $owner = User::query()->findOrFail($task->user_id);

        return $this->as($owner, fn () => HelperTask::query()->findOrFail($task->id));
    }

    private function assertState(string $state, HelperTask $task, ?string $errorCode = null): void
    {
        $task = $this->fresh($task);
        $this->assertSame([$state, $errorCode], [$task->state->value, $task->error_code]);
    }
}
