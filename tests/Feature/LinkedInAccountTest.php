<?php

namespace Tests\Feature;

use App\Enums\HelperCapability;
use App\Enums\LinkedInUse;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\HelperTaskTypes;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use App\Support\LinkedInLimits;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\LinkedInProbeTask;
use Tests\Fixtures\ProbeTask;
use Tests\TestCase;

class LinkedInAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    private string $token;

    private string $otherToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        app(HelperTaskTypes::class)->register(new LinkedInProbeTask, new ProbeTask(HelperCapability::Browser));
        app(LinkedInIntegration::class)->turnOn($this->user);
        $this->token = $this->link($this->user);
        $this->otherToken = $this->link($this->other);
    }

    public function test_connecting_shows_only_whether_and_when(): void
    {
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('linkedin/Show')
            ->where('connected', false)
            ->where('checked_at', null)
            ->where('paused', null)
            ->where('has_helper', true)
            ->where('task', null));

        $this->actingAs($this->user)->post(route('linkedin.connect'))->assertRedirect(route('linkedin.show'));
        $this->post(route('linkedin.connect'));
        $this->assertDatabaseCount('helper_tasks', 1);

        $id = $this->next()->assertJsonPath('task.type', 'linkedin_connect')->json('task.id');
        $this->assertSame('{}', json_encode($this->fresh($id)->input));
        $this->callApi("tasks/{$id}/result", ['result' => ['connected' => true, 'cookie' => 'li_at']])->assertUnprocessable();
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('connected', false)
            ->where('task', ['type' => 'linkedin_connect', 'state' => 'failed', 'error_code' => 'invalid_result']));

        $this->connect();
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('connected', true)
            ->where('checked_at', now()->toJSON())
            ->missing('connected_helper_id'));
        $this->page($this->other)->assertInertia(fn (Assert $page) => $page->where('connected', false));
    }

    public function test_a_check_that_finds_no_session_says_so(): void
    {
        $this->connect();
        $this->connect(connected: false);

        $this->assertFalse($this->account()->isConnected());
        $this->assertSame(now()->toJSON(), $this->account()->checked_at?->toJSON());
    }

    public function test_the_button_removes_the_session_through_the_helper(): void
    {
        $this->connect();
        $this->travel(61)->seconds();
        $this->actingAs($this->user)->post(route('linkedin.disconnect'));
        $this->assertTrue($this->account()->isConnected());

        $id = $this->next()->assertJsonPath('task.type', 'linkedin_disconnect')->json('task.id');
        $this->callApi("tasks/{$id}/result", ['result' => ['removed' => true]])->assertOk();

        $this->assertFalse($this->account()->isConnected());
    }

    public function test_removing_the_computer_ends_the_connection(): void
    {
        $this->connect();
        $helper = $this->as($this->user, fn () => Helper::query()->sole());

        $this->actingAs($this->user)->delete(route('helpers.destroy', $helper));

        $this->assertFalse($this->account()->isConnected());
    }

    public function test_only_the_computer_with_the_session_gets_the_work(): void
    {
        $second = $this->link($this->user);
        $this->connect();
        $this->travel(61)->seconds();
        $task = $this->add();

        $this->next($second)->assertExactJson(['task' => null]);
        $this->next()->assertJsonPath('task.id', $task->id);
    }

    public function test_the_person_sets_limits_below_the_maximum(): void
    {
        $this->limits(30, 15)->assertRedirect(route('linkedin.show'))->assertSessionHasNoErrors();
        $this->page()->assertInertia(fn (Assert $page) => $page->where('limits', [
            ['use' => 'search', 'per_day' => 30, 'max' => 30, 'used' => 0],
            ['use' => 'application', 'per_day' => 15, 'max' => 15, 'used' => 0],
        ]));
        $this->page($this->other)->assertInertia(fn (Assert $page) => $page
            ->where('limits.0.per_day', 10)
            ->where('limits.1.per_day', 5));

        $this->limits(31, 15)->assertSessionHasErrors('search');
        $this->limits(30, 16)->assertSessionHasErrors('application');
        $this->limits(-1, 1)->assertSessionHasErrors('search');
        $this->assertSame(30, $this->account()->searches_per_day);

        config(['linkedin.max_per_day.search' => 4]);
        $this->assertSame(4, $this->account()->perDay(LinkedInUse::Search));
    }

    public function test_the_daily_limit_holds_whatever_the_helper_does(): void
    {
        $this->limits(2, 5);
        $this->runTask();
        // A failed attempt was also a visit.
        $id = $this->add()->id;
        $this->travel(61)->seconds();
        $this->next()->assertJsonPath('task.id', $id);
        $this->callApi("tasks/{$id}/stop", ['state' => 'queued', 'error_code' => 'helper_stopped'])->assertOk();
        $this->travel(61)->seconds();

        $this->next()->assertExactJson(['task' => null]);
        // Neither another computer nor removing the session starts over.
        $second = $this->link($this->user);
        $this->report('session_removed');
        $this->next($second)->assertExactJson(['task' => null]);
        $this->assertDatabaseHas('helper_tasks', ['id' => $id, 'state' => 'queued']);

        // Applications and other people have their own count.
        app(HelperTaskTypes::class)->register(new LinkedInProbeTask(LinkedInUse::Application));
        $this->next()->assertJsonPath('task.id', $id);
        $others = $this->add($this->other);
        $this->next($this->otherToken)->assertJsonPath('task.id', $others->id);
        $this->page()->assertInertia(fn (Assert $page) => $page->where('limits.0.used', 2)->where('limits.1.used', 1));
    }

    public function test_the_count_starts_over_at_midnight_in_lisbon(): void
    {
        $this->travelTo('2027-07-15 22:30:00');
        $this->limits(1, 5);
        $this->runTask();
        $task = $this->add();
        $this->travelTo('2027-07-15 22:59:00');
        $this->next()->assertExactJson(['task' => null]);

        $this->travelTo('2027-07-15 23:00:00');
        $this->next()->assertJsonPath('task.id', $task->id);
        $this->assertSame(1, $this->account()->usedToday(LinkedInUse::Search));
    }

    public function test_a_limit_of_zero_allows_nothing(): void
    {
        $this->limits(0, 0);
        $this->add();

        $this->next()->assertExactJson(['task' => null]);
    }

    public function test_one_at_a_time_with_a_pause_after_each(): void
    {
        $first = $this->add();
        $second = $this->add();
        $probe = $this->as($this->user, fn () => app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']));
        $this->next()->assertJsonPath('task.id', $first->id);

        // Other browser work does not wait for LinkedIn.
        $this->next()->assertJsonPath('task.id', $probe->id);
        $this->callApi("tasks/{$probe->id}/result", ['result' => ['text' => 'x']])->assertOk();
        $this->next($this->link($this->user))->assertExactJson(['task' => null]);

        $this->travel(90)->seconds();
        $this->callApi("tasks/{$first->id}/result", ['result' => ['text' => 'x']])->assertOk();
        $this->travel(59)->seconds();
        $this->next()->assertExactJson(['task' => null]);
        $this->travel(1)->seconds();
        $this->next()->assertJsonPath('task.id', $second->id);
    }

    public function test_of_two_computers_at_once_only_one_starts(): void
    {
        $task = $this->add();
        $type = app(HelperTaskTypes::class)->get('linkedin_probe');
        $this->assertInstanceOf(LinkedInProbeTask::class, $type);

        $this->as($this->user, function () use ($type, $task): void {
            $helper = Helper::query()->sole();
            // The other one takes the turn between the read and the write.
            LinkedInAccount::retrieved(function (LinkedInAccount $account): void {
                LinkedInAccount::flushEventListeners();
                LinkedInAccount::query()->toBase()->where('id', $account->id)->increment('turn');
            });
            LinkedInAccount::current();
            $this->assertTrue(app(LinkedInLimits::class)->start($type, $task, $helper));

            LinkedInAccount::retrieved(fn (LinkedInAccount $account) => LinkedInAccount::query()->toBase()->where('id', $account->id)->increment('turn'));
            $this->assertFalse(app(LinkedInLimits::class)->start($type, $task, $helper));
            LinkedInAccount::flushEventListeners();
        });

        $this->assertSame(1, $this->account()->searches_used);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function objections(): array
    {
        return [
            'captcha' => ['captcha', true],
            'security check' => ['security_check', true],
            'warning' => ['warning', true],
            'sign-in page' => ['sign_in_page', true],
            'an application nobody knows about' => ['unconfirmed', true],
            'end of the session' => ['signed_out', false],
        ];
    }

    #[DataProvider('objections')]
    public function test_an_objection_pauses_everything_until_the_person_resumes(string $event, bool $stillConnected): void
    {
        $this->connect();
        $this->travel(61)->seconds();
        $running = $this->add();
        $waiting = $this->add();
        $others = $this->add($this->other);
        $this->next();

        $this->report($event)->assertExactJson(['paused' => true]);
        $this->callApi("tasks/{$running->id}/stop", ['state' => 'waiting_for_user', 'error_code' => "linkedin_{$event}"])->assertOk();
        $this->travel(1)->days();

        $this->next()->assertExactJson(['task' => null]);
        $this->next($this->otherToken)->assertJsonPath('task.id', $others->id);
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('linkedInPaused', true)
            ->where('connected', $stillConnected)
            ->where('paused', ['at' => '2027-01-15T12:02:02.000000Z', 'reason' => $event]));
        $this->page($this->other)->assertInertia(fn (Assert $page) => $page->where('linkedInPaused', false)->where('paused', null));
        $this->actingAs($this->user)->get(route('helper-tasks.index'));
        $this->assertNotSame("linkedin.reason.{$event}", __("linkedin.reason.{$event}"));
        $this->assertNotSame("helper_tasks.error.linkedin_{$event}", __("helper_tasks.error.linkedin_{$event}"));

        // Someone else cannot resume it.
        $this->actingAs($this->other)->post(route('linkedin.resume'));
        $this->assertTrue($this->account()->isPaused());

        $this->actingAs($this->user)->post(route('linkedin.resume'))->assertRedirect(route('linkedin.show'));
        $this->next()->assertJsonPath('task.id', $waiting->id);
    }

    public function test_the_person_can_sign_in_while_it_is_paused_and_it_stays_paused(): void
    {
        $this->report('signed_out');
        $this->add();

        $this->connect();

        $this->assertTrue($this->account()->isConnected());
        $this->assertTrue($this->account()->isPaused());
        $this->travel(61)->seconds();
        $this->next()->assertExactJson(['task' => null]);
    }

    public function test_the_first_reason_stays(): void
    {
        $this->report('captcha');
        $this->travel(5)->minutes();
        $this->report('warning');

        $this->assertSame('captcha', $this->account()->pause_reason?->value);
        $this->assertSame('2027-01-15T12:00:00.000000Z', $this->account()->paused_at?->toJSON());
    }

    public function test_only_the_computer_with_the_session_reports_its_end(): void
    {
        $this->connect();
        $this->report('session_removed', $this->link($this->user))->assertExactJson(['paused' => false]);
        $this->report('session_removed', $this->otherToken);
        $this->assertTrue($this->account()->isConnected());

        $this->report('session_removed');
        $this->assertFalse($this->account()->isConnected());
    }

    public function test_an_unclear_report_changes_nothing(): void
    {
        foreach (['', 'tudo_bem', ['captcha'], null] as $event) {
            $this->callApi('linkedin/report', ['event' => $event])->assertUnprocessable();
        }

        $this->postJson('api/helper/v1/linkedin/report', ['event' => 'captcha'], ['Authorization' => 'Bearer x'])->assertUnauthorized();
        $this->assertDatabaseMissing('linked_in_accounts', ['pause_reason' => 'captcha']);
    }

    public function test_with_the_switch_off_nothing_is_there(): void
    {
        $this->report('captcha');
        app(LinkedInIntegration::class)->turnOff($this->user);

        $this->report('captcha')->assertNotFound();
        $this->page()->assertNotFound();
        $this->post(route('linkedin.connect'))->assertNotFound();
        $this->post(route('linkedin.disconnect'))->assertNotFound();
        $this->post(route('linkedin.resume'))->assertNotFound();
        $this->limits(1, 1)->assertNotFound();
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('linkedInPaused', false));

        // The browser still works for other sites.
        $probe = $this->as($this->user, fn () => app(HelperTaskQueue::class)->add('browser_probe', ['text' => 'x']));
        $this->next()->assertJsonPath('task.id', $probe->id);
    }

    public function test_guests_go_to_the_login(): void
    {
        $this->get(route('linkedin.show'))->assertRedirect(route('login'));
        $this->post(route('linkedin.resume'))->assertRedirect(route('login'));
    }

    private function connect(bool $connected = true): void
    {
        $this->travel(61)->seconds();
        $this->actingAs($this->user)->post(route('linkedin.connect'));
        $id = $this->next()->assertJsonPath('task.type', 'linkedin_connect')->json('task.id');
        $this->callApi("tasks/{$id}/result", ['result' => ['connected' => $connected]])->assertOk();
    }

    private function runTask(): void
    {
        $id = $this->add()->id;
        $this->next()->assertJsonPath('task.id', $id);
        $this->callApi("tasks/{$id}/result", ['result' => ['text' => 'x']])->assertOk();
    }

    /**
     * @return TestResponse<Response>
     */
    private function page(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->get(route('linkedin.show'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function limits(int $searches, int $applications): TestResponse
    {
        return $this->actingAs($this->user)->put(route('linkedin.limits'), ['search' => $searches, 'application' => $applications]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function report(string $event, ?string $token = null): TestResponse
    {
        return $this->callApi('linkedin/report', ['event' => $event], $token);
    }

    /**
     * @return TestResponse<Response>
     */
    private function next(?string $token = null): TestResponse
    {
        return $this->callApi('tasks/next', ['capabilities' => ['browser'], 'versions' => [
            'linkedin_connect' => [1], 'linkedin_disconnect' => [1], 'linkedin_probe' => [1], 'browser_probe' => [1],
        ]], $token);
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

    private function add(?User $user = null): HelperTask
    {
        return $this->as($user ?? $this->user, fn () => app(HelperTaskQueue::class)->add('linkedin_probe', ['text' => 'x']));
    }

    private function link(User $user): string
    {
        return $this->as($user, fn () => Helper::link('Portátil'))[1];
    }

    private function account(): LinkedInAccount
    {
        return $this->as($this->user, fn () => LinkedInAccount::current());
    }

    private function fresh(string $id): HelperTask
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
