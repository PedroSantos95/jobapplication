<?php

namespace Tests\Feature;

use App\Actions\SaveJobPosting;
use App\Enums\HelperCapability;
use App\Enums\HelperTaskState;
use App\Enums\JobSource;
use App\Exceptions\HelperTaskNotAllowed;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\HelperTaskType;
use App\HelperTasks\HelperTaskTypes;
use App\HelperTasks\LinkedInTask;
use App\Http\Middleware\EnsureLinkedInIsOn;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\JobPosting;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\LinkedInProbeTask;
use Tests\Fixtures\ProbeTask;
use Tests\TestCase;

class LinkedInIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /** Routes about LinkedIn that must work while it is off. */
    private const array ALWAYS_OPEN = ['admin.settings.linkedin'];

    private User $admin;

    private User $user;

    private LinkedInProbeTask $probe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->admin, $this->user] = $this->createTwoUsers();
        $this->admin->forceFill(['is_admin' => true])->save();
        $this->probe = new LinkedInProbeTask;
    }

    public function test_every_linkedin_task_type_and_route_is_behind_the_switch(): void
    {
        $this->assertSame([], $this->uncoveredTypes());
        $this->assertSame([], $this->uncoveredRoutes());

        foreach (self::ALWAYS_OPEN as $name) {
            $this->assertTrue(Router::has($name), "{$name} no longer exists.");
        }
    }

    public function test_an_uncovered_task_type_or_route_would_be_noticed(): void
    {
        $this->registerProbe();
        app(HelperTaskTypes::class)->register(new class extends HelperTaskType
        {
            public function name(): string
            {
                return 'linkedin_forgotten';
            }

            public function capability(): HelperCapability
            {
                return HelperCapability::Browser;
            }
        });
        Router::get('linkedin/covered', fn () => 'ok')->middleware(EnsureLinkedInIsOn::class);
        Router::get('linkedin/forgotten', fn () => 'ok');

        $this->assertSame(['linkedin_forgotten'], $this->uncoveredTypes());
        $this->assertSame(['linkedin/forgotten'], $this->uncoveredRoutes());
    }

    public function test_a_new_installation_starts_with_it_off(): void
    {
        $this->assertFalse($this->isOn());
        $this->assertDatabaseCount('app_settings', 0);

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('admin/Settings')
            ->where('linkedInEnabled', false)
            ->where('linkedIn', ['enabled' => false, 'last_change' => null]));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function unreadable(): array
    {
        return [
            'empty' => [null],
            'broken' => ['{tru'],
            'text' => ['"true"'],
            'number' => ['1'],
            'list' => ['[true]'],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_a_value_that_is_not_true_counts_as_off(?string $value): void
    {
        $this->set(true);
        DB::table('app_settings')->update(['value' => $value]);

        $this->assertFalse($this->isOn());
    }

    public function test_without_the_setting_or_its_table_it_is_off(): void
    {
        $this->set(true);
        $this->assertTrue($this->isOn());
        DB::table('app_settings')->delete();
        $this->assertFalse($this->isOn());

        Exceptions::fake();
        Schema::drop('app_settings');
        $this->assertFalse($this->isOn());
        Exceptions::assertReportedCount(1);
    }

    public function test_only_administrators_reach_the_page_and_its_endpoint(): void
    {
        $unverified = User::factory()->unverified()->create()->forceFill(['is_admin' => true]);
        $unverified->save();

        foreach ([null, $this->user, $unverified] as $person) {
            $person === null ? auth()->logout() : $this->actingAs($person);

            $this->get(route('admin.settings.edit'))->assertNotFound();
            $this->put(route('admin.settings.linkedin'), ['enabled' => true])->assertNotFound();
            $this->put(route('admin.settings.linkedin'), ['enabled' => 'talvez'])->assertNotFound();
        }

        $this->assertFalse($this->isOn());
        $this->assertDatabaseCount('app_setting_changes', 0);
        $this->page()->assertOk();
    }

    public function test_the_website_makes_nobody_an_administrator(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Rui', 'email' => 'rui@example.com', 'password' => 'password',
            'password_confirmation' => 'password', 'is_admin' => true,
        ]);
        $this->assertFalse(User::query()->where('email', 'rui@example.com')->sole()->is_admin);

        $this->actingAs($this->user)->patch(route('profile.update'), [
            'name' => 'Outro', 'email' => $this->user->email, 'is_admin' => true,
        ])->assertRedirect();
        $this->assertSame('Outro', $this->user->refresh()->name);
        $this->assertFalse($this->user->is_admin);
    }

    public function test_a_command_names_an_administrator(): void
    {
        $this->artisan('admin:grant', ['email' => 'ninguem@example.com'])->assertFailed();

        $unverified = User::factory()->unverified()->create();
        $this->artisan('admin:grant', ['email' => $unverified->email])->assertFailed();
        $this->assertFalse($unverified->refresh()->is_admin);

        $this->artisan('admin:grant', ['email' => ' '.strtoupper($this->user->email)])->assertSuccessful();
        $this->assertTrue($this->user->refresh()->is_admin);
        $this->actingAs($this->user)->get(route('admin.settings.edit'))->assertOk();
    }

    public function test_each_change_records_who_made_it_and_when(): void
    {
        $this->set(true)->assertRedirect(route('admin.settings.edit'));
        $this->assertTrue($this->isOn());
        $this->travel(5)->minutes();
        // Already on, so nothing changes.
        $this->set(true);
        $this->assertDatabaseCount('app_setting_changes', 1);
        $this->assertLastChange(true, $this->admin->name, '2027-01-15T12:00:00.000000Z');

        $second = User::factory()->create()->forceFill(['is_admin' => true]);
        $second->save();
        $this->set(false, $second);
        $this->assertDatabaseCount('app_setting_changes', 2);
        $this->assertLastChange(false, $second->name, '2027-01-15T12:05:00.000000Z');

        $this->deleteAccount($second);
        $this->assertLastChange(false, null, '2027-01-15T12:05:00.000000Z');
    }

    public function test_an_unclear_value_changes_nothing(): void
    {
        $this->set(true);

        foreach ([[], ['enabled' => null], ['enabled' => 'talvez']] as $data) {
            $this->actingAs($this->admin)->putJson(route('admin.settings.linkedin'), $data)->assertUnprocessable();
        }

        $this->assertTrue($this->isOn());
    }

    public function test_routes_and_screens_follow_the_switch(): void
    {
        Router::get('linkedin/probe', fn () => 'ok')->middleware(['web', 'auth', EnsureLinkedInIsOn::class]);

        foreach ([false, true, false] as $on) {
            $this->set($on);
            $this->actingAs($this->user)->get('linkedin/probe')->assertStatus($on ? 200 : 404);
            $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('linkedInEnabled', $on));
        }

        auth()->logout();
        $this->set(true);
        auth()->logout();
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('linkedInEnabled', false));
    }

    public function test_no_task_is_created_while_it_is_off(): void
    {
        $this->registerProbe();

        $this->expectException(HelperTaskNotAllowed::class);
        $this->add($this->user);
    }

    public function test_turning_it_off_cancels_the_queue_of_everybody_and_nothing_else(): void
    {
        $this->registerProbe();
        $this->set(true);
        $own = $this->add($this->admin);
        $others = $this->add($this->user);
        $check = $this->add($this->user, 'ai_check', ['prompt' => 'Diga olá.']);

        $this->set(false);

        $this->assertTask('cancelled', $own, 'not_allowed');
        $this->assertTask('cancelled', $others, 'not_allowed');
        $this->assertTask('queued', $check);
    }

    public function test_a_running_task_stops_before_its_final_action(): void
    {
        $this->registerProbe();
        $this->set(true);
        $task = $this->add($this->user);
        $token = $this->link($this->user);
        $this->next($token)->assertJsonPath('task.id', $task->id)->assertJsonPath('task.linkedin_enabled', true);
        $this->callApi($token, "tasks/{$task->id}/renew")->assertOk()->assertJsonPath('linkedin_enabled', true);

        $this->set(false);
        $this->assertTask('running', $task);

        $this->callApi($token, "tasks/{$task->id}/submission")->assertConflict()
            ->assertExactJson(['state' => 'cancelled', 'error_code' => 'not_allowed']);
        $this->assertTask('cancelled', $task, 'not_allowed');
        $this->next($token)->assertExactJson(['task' => null]);
    }

    public function test_a_result_that_arrives_after_it_is_off_is_dropped(): void
    {
        $this->registerProbe();
        $this->set(true);
        $task = $this->add($this->user);
        $token = $this->link($this->user);
        $this->next($token);
        $this->set(false);

        $this->callApi($token, "tasks/{$task->id}/result", ['result' => ['text' => 'x']])->assertConflict();
        $this->assertTask('cancelled', $task, 'not_allowed');
        $this->assertSame([], $this->probe->applied);
    }

    public function test_what_was_already_submitted_is_still_recorded(): void
    {
        $this->registerProbe();
        $this->set(true);
        $token = $this->link($this->user);
        $finished = $this->add($this->user);
        $this->next($token);
        $this->callApi($token, "tasks/{$finished->id}/submission")->assertOk();
        // One person has one LinkedIn task at a time, so this is someone else.
        $interrupted = $this->add($this->admin);
        $adminToken = $this->link($this->admin);
        $this->next($adminToken)->assertJsonPath('task.id', $interrupted->id);
        $this->callApi($adminToken, "tasks/{$interrupted->id}/submission")->assertOk();

        $this->set(false);

        $this->callApi($token, "tasks/{$finished->id}/result", ['result' => ['text' => 'x']])->assertOk();
        $this->assertTask('succeeded', $finished);
        $this->assertSame([['text' => 'x']], $this->probe->applied);

        // It may have been sent, so the person has to check instead.
        $this->callApi($adminToken, "tasks/{$interrupted->id}/renew")->assertConflict();
        $this->assertTask('waiting_for_user', $interrupted, 'may_have_submitted');
        $this->assertRetry($interrupted, false);
        $this->set(true);
        $this->assertRetry($interrupted, true);
    }

    public function test_a_task_given_back_after_it_is_off_is_cancelled_by_the_schedule(): void
    {
        $this->registerProbe();
        $this->set(true);
        $task = $this->add($this->user);
        $this->next($this->link($this->user));
        $this->set(false);
        $this->travel(121)->seconds();

        $this->artisan('helper-tasks:tidy')->assertSuccessful();

        $this->assertTask('cancelled', $task, 'not_allowed');
    }

    public function test_saved_jobs_and_pasted_links_are_not_affected(): void
    {
        $this->set(true);
        $save = fn (string $id) => $this->as($this->user, fn () => app(SaveJobPosting::class)->handle(JobSource::LinkedIn, [
            'title' => 'Programadora', 'company' => 'Exemplo Lda', 'description' => 'Texto do anúncio.', 'url' => "https://www.linkedin.com/jobs/view/{$id}",
        ]));
        $before = $save('1234567');

        $this->set(false);
        $after = $save('7654321');

        $this->assertSame([$before->id, $after->id], $this->as($this->user, fn () => JobPosting::query()->oldest('id')->pluck('id')->all()));
        $this->actingAs($this->user)->get(route('jobs.show', $before))->assertOk();
        $this->set(true);
        $this->actingAs($this->user)->get(route('jobs.show', $before))->assertOk();
    }

    /**
     * Task types that mention LinkedIn anywhere in their class and do not
     * answer with the switch.
     *
     * @return list<string>
     */
    private function uncoveredTypes(): array
    {
        $uncovered = array_filter(app(HelperTaskTypes::class)->all(), function (HelperTaskType $type): bool {
            $class = new ReflectionClass($type);
            $source = $class->isAnonymous() ? '' : (string) file_get_contents((string) $class->getFileName());

            return stripos($type->name().$source, 'linkedin') !== false && ! $type instanceof LinkedInTask;
        });

        return array_keys($uncovered);
    }

    /**
     * @return list<string>
     */
    private function uncoveredRoutes(): array
    {
        $uncovered = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (stripos("{$route->uri()} {$route->getName()} {$route->getActionName()}", 'linkedin') !== false
                && ! in_array($route->getName(), self::ALWAYS_OPEN, true)
                && ! in_array(EnsureLinkedInIsOn::class, $route->gatherMiddleware(), true)) {
                $uncovered[] = $route->uri();
            }
        }

        return $uncovered;
    }

    private function registerProbe(): void
    {
        app(HelperTaskTypes::class)->register($this->probe, new ProbeTask(HelperCapability::Browser));
    }

    private function isOn(): bool
    {
        return app(LinkedInIntegration::class)->isOn();
    }

    /**
     * @return TestResponse<Response>
     */
    private function set(bool $on, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->put(route('admin.settings.linkedin'), ['enabled' => $on]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function page(): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.settings.edit'));
    }

    private function assertLastChange(bool $on, ?string $by, string $at): void
    {
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('linkedIn', ['enabled' => $on, 'last_change' => ['enabled' => $on, 'by' => $by, 'at' => $at]]));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function add(User $user, string $type = 'linkedin_probe', array $input = ['text' => 'x']): HelperTask
    {
        return $this->as($user, fn () => app(HelperTaskQueue::class)->add($type, $input));
    }

    private function link(User $user): string
    {
        return $this->as($user, fn () => Helper::link('Portátil'))[1];
    }

    /**
     * @return TestResponse<Response>
     */
    private function next(string $token): TestResponse
    {
        return $this->callApi($token, 'tasks/next', ['capabilities' => ['browser'], 'versions' => ['linkedin_probe' => [1]]]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function callApi(string $token, string $path, array $data = []): TestResponse
    {
        return $this->withToken($token)->postJson("api/helper/v1/{$path}", ['attempt' => 1, ...$data]);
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

    private function assertTask(string $state, HelperTask $task, ?string $errorCode = null): void
    {
        $task = $this->as(User::query()->findOrFail($task->user_id), fn () => HelperTask::query()->findOrFail($task->id));
        $this->assertSame([HelperTaskState::from($state), $errorCode], [$task->state, $task->error_code]);
    }

    private function assertRetry(HelperTask $task, bool $possible): void
    {
        $this->actingAs(User::query()->findOrFail($task->user_id))->get(route('helper-tasks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tasks', fn ($tasks) => collect($tasks)->firstWhere('id', $task->id)['can_retry'] === $possible));
    }
}
