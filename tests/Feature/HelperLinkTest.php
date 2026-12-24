<?php

namespace Tests\Feature;

use App\Enums\HelperCapability;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class HelperLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
    }

    public function test_a_code_links_a_computer_to_the_account_that_asked_for_it(): void
    {
        $code = $this->code();
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-TV-Z2-9]{4}-[A-HJKMNP-TV-Z2-9]{4}$/', $code);

        // Typed by hand, so case and separators do not matter.
        $token = $this->link(' '.strtolower(str_replace('-', ' ', $code)))->assertCreated()->json('token');

        $this->actingAs($this->user)->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->has('helpers', 1)
            ->where('helpers.0.name', 'Portátil')
            ->where('helpers.0.version', '0.1.0')
            ->where('helpers.0.last_seen_at', '2027-01-15T12:00:00.000000Z')
            ->missing('helpers.0.token_hash'));
        $this->actingAs($this->other)->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page->where('helpers', []));

        $this->next($token)->assertOk();
    }

    public function test_a_code_works_once(): void
    {
        $code = $this->code();

        $this->link($code)->assertCreated();
        $this->link($code)->assertUnprocessable()->assertExactJson(['error_code' => 'invalid_code']);
        $this->assertDatabaseCount('helpers', 1);
    }

    public function test_a_code_expires(): void
    {
        $code = $this->code();
        $this->travel(10)->minutes();

        $this->link($code)->assertUnprocessable();
        $this->assertDatabaseCount('helpers', 0);
    }

    public function test_a_new_code_replaces_only_the_previous_one_of_the_same_person(): void
    {
        $first = $this->code();
        $others = $this->code($this->other);
        $second = $this->code();

        $this->link($first)->assertUnprocessable();
        $this->link($second)->assertCreated();
        $this->link($others)->assertCreated();
        $this->assertSame([$this->user->id, $this->other->id], DB::table('helpers')->orderBy('id')->pluck('user_id')->all());
    }

    public function test_the_code_is_not_stored(): void
    {
        $code = $this->code();
        $stored = json_encode(DB::table('helper_link_codes')->first(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString(str_replace('-', '', $code), $stored);
        $this->assertStringNotContainsString(hash('sha256', str_replace('-', '', $code)), $stored);
    }

    public function test_someone_no_longer_allowed_cannot_link(): void
    {
        $code = $this->code();
        $this->allowOnly($this->other->email);

        $this->link($code)->assertForbidden();
        $this->assertDatabaseCount('helpers', 0);
    }

    public function test_a_malformed_request_does_not_use_the_code(): void
    {
        $code = $this->code();

        $this->link($code, ['name' => ''])->assertJsonValidationErrors('name');
        $this->link($code, ['version' => 'nova'])->assertJsonValidationErrors('version');
        $this->link($code)->assertCreated();
    }

    public function test_guessing_codes_is_limited_apart_from_the_rest_of_the_api(): void
    {
        $token = $this->link($this->code())->json('token');

        for ($i = 0; $i < 12; $i++) {
            $this->next($token)->assertOk();
        }

        for ($i = 0; $i < 9; $i++) {
            $this->link('AAAA-AAAA')->assertUnprocessable();
        }

        $this->link($this->code())->assertTooManyRequests();
        $this->next($token)->assertOk();
    }

    public function test_each_request_updates_the_last_contact_and_version(): void
    {
        $token = $this->link($this->code())->json('token');

        $this->travel(1)->minutes();
        $this->next($token, '0.2.0');
        $this->assertDatabaseHas('helpers', ['version' => '0.2.0', 'last_seen_at' => '2027-01-15 12:01:00']);

        $this->travel(1)->minutes();
        $this->next($token, '<b>mau</b>');
        $this->assertDatabaseHas('helpers', ['version' => '0.2.0', 'last_seen_at' => '2027-01-15 12:02:00']);
    }

    public function test_the_page_says_whether_the_helper_is_online_paused_or_away(): void
    {
        $token = $this->link($this->code())->json('token');

        $this->next($token, config('helper.latest_version'));
        $this->assertHelper('online', null, 'ready');

        // Nothing is handed out, and what is asked for waits.
        $this->post(route('helpers.check'));
        $this->next($token, config('helper.latest_version'), ['paused' => true])->assertExactJson(['task' => null]);
        $this->assertHelper('paused', null, 'away');

        $this->next($token, config('helper.latest_version'))->assertJsonPath('task.type', 'ai_check');
        $this->assertHelper('online', null, 'ready');

        $this->travel(3)->minutes();
        $this->assertHelper('offline', null, 'away');
    }

    public function test_a_helper_hears_about_a_newer_version_and_goes_on(): void
    {
        config(['helper.latest_version' => '0.10.0']);
        $token = $this->link($this->code())->json('token');
        $this->actingAs($this->user)->post(route('helpers.check'));

        $this->next($token, '0.9.0')
            ->assertOk()
            ->assertJsonPath('latest_version', '0.10.0')
            ->assertJsonPath('task.type', 'ai_check');
        $this->assertHelper('online', '0.10.0', 'ready');

        $this->next($token, '0.10.0')->assertExactJson(['task' => null]);
        $this->assertHelper('online', null, 'ready');
    }

    public function test_a_helper_that_is_too_old_gets_no_tasks_until_it_is_updated(): void
    {
        config(['helper.latest_version' => '0.10.0', 'helper.minimum_version' => '0.10.0']);
        $token = $this->link($this->code())->json('token');
        $this->actingAs($this->user)->post(route('helpers.check'));

        $this->next($token, '0.9.0')
            ->assertStatus(426)
            ->assertExactJson(['error_code' => 'helper_outdated', 'latest_version' => '0.10.0']);
        $this->assertDatabaseHas('helper_tasks', ['state' => 'queued', 'attempts' => 0]);
        $this->assertHelper('outdated', '0.10.0', 'away');

        // The other person has a computer of their own, which is not affected.
        $others = $this->link($this->code($this->other))->json('token');
        $this->next($others, '0.10.0')->assertExactJson(['task' => null]);

        $this->next($token, '0.10.0')->assertJsonPath('task.type', 'ai_check');
    }

    public function test_an_update_during_a_task_lets_it_finish(): void
    {
        $token = $this->link($this->code())->json('token');
        $this->actingAs($this->user)->post(route('helpers.check'));
        $id = $this->next($token)->json('task.id');
        config(['helper.minimum_version' => '0.10.0']);

        $this->postJson("api/helper/v1/tasks/{$id}/result", ['attempt' => 1, 'result' => ['answer' => 'Pronto.']], [
            'Authorization' => "Bearer {$token}",
            'X-Helper-Version' => '0.1.0',
        ])->assertOk()->assertJsonPath('state', 'succeeded');
    }

    public function test_the_app_knows_the_version_of_the_helper_in_this_repository(): void
    {
        $package = json_decode((string) file_get_contents(base_path('helper/package.json')), flags: JSON_THROW_ON_ERROR);

        $this->assertSame($package->version, config('helper.latest_version'));
        $this->assertTrue(version_compare(config('helper.minimum_version'), $package->version, '<='));
    }

    public function test_the_page_has_the_address_of_the_installer_when_there_is_one(): void
    {
        $page = fn (?string $url) => $this->actingAs($this->user)->get(route('helpers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('download_url', $url));

        config(['helper.download_url' => '']);
        $page(null);
        config(['helper.download_url' => 'https://example.test/setup.exe']);
        $page('https://example.test/setup.exe');
    }

    public function test_a_removed_helper_stops_and_its_task_returns_to_the_queue(): void
    {
        $token = $this->link($this->code())->json('token');
        $this->actingAs($this->user)->post(route('helpers.check'))->assertRedirect(route('helper-tasks.index'));
        $id = $this->next($token)->json('task.id');
        $helper = $this->as($this->user, fn () => Helper::query()->sole());

        $this->actingAs($this->user)->delete(route('helpers.destroy', $helper))->assertRedirect(route('helpers.index'));

        $this->postJson("api/helper/v1/tasks/{$id}/renew", ['attempt' => 1], ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->next($token)->assertUnauthorized();
        $this->assertDatabaseHas('helper_tasks', ['id' => $id, 'state' => 'queued', 'error_code' => 'helper_removed']);
    }

    public function test_removing_one_computer_leaves_the_tasks_of_another(): void
    {
        $token = $this->link($this->code())->json('token');
        $this->actingAs($this->user)->post(route('helpers.check'));
        $this->next($token);
        [$second] = $this->as($this->user, fn () => Helper::link('Outro'));

        $this->delete(route('helpers.destroy', $second));

        $this->assertDatabaseHas('helper_tasks', ['state' => 'running']);
        $this->assertDatabaseCount('helpers', 1);
    }

    public function test_nobody_can_remove_the_computer_of_someone_else(): void
    {
        [$helper] = $this->as($this->user, fn () => Helper::link('Portátil'));

        $this->actingAs($this->other)->delete(route('helpers.destroy', $helper))->assertNotFound();
        $this->assertDatabaseCount('helpers', 1);
    }

    public function test_the_ai_check_is_queued_once_for_the_person_who_asks(): void
    {
        $this->actingAs($this->user)->post(route('helpers.check'));
        $this->post(route('helpers.check'));
        $this->actingAs($this->other)->post(route('helpers.check'));

        $this->assertSame([$this->user->id, $this->other->id], DB::table('helper_tasks')->orderBy('id')->pluck('user_id')->all());

        [$helper] = $this->as($this->user, fn () => Helper::link('Portátil'));
        $task = $this->as($this->user, fn (): ?HelperTask => app(HelperTaskQueue::class)->claim($helper, [HelperCapability::Ai], ['ai_check' => [1]]));
        $this->assertSame(__('helpers.check_prompt'), $task?->input?->prompt);
    }

    public function test_guests_get_nothing(): void
    {
        $this->post(route('helpers.code'))->assertRedirect(route('login'));
        $this->post(route('helpers.check'))->assertRedirect(route('login'));
        $this->assertDatabaseCount('helper_link_codes', 0);
    }

    private function code(?User $user = null): string
    {
        $response = $this->actingAs($user ?? $this->user)->post(route('helpers.code'))->assertRedirect(route('helpers.index'));
        $code = $response->getSession()->get('inertia.flash_data')['helperLinkCode'];
        auth()->logout();

        $this->assertSame(now()->addMinutes(10)->toJSON(), $code['expires_at']);

        return $code['code'];
    }

    /**
     * @param  array<string, string>  $data
     * @return TestResponse<Response>
     */
    private function link(string $code, array $data = []): TestResponse
    {
        return $this->postJson('api/helper/v1/link', ['code' => $code, 'name' => 'Portátil', 'version' => '0.1.0', ...$data]);
    }

    private function assertHelper(string $state, ?string $newer, string $availability): void
    {
        $this->actingAs($this->user)->get(route('helpers.index'))->assertInertia(fn (Assert $page) => $page
            ->has('helpers', 1)
            ->where('helpers.0.state', $state)
            ->where('helpers.0.newer_version', $newer));
        $this->assertSame($availability, $this->as($this->user, fn () => Helper::availability()));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function next(string $token, string $version = '0.1.0', array $data = []): TestResponse
    {
        return $this->postJson('api/helper/v1/tasks/next', ['capabilities' => ['ai'], 'versions' => ['ai_check' => [1]], ...$data], [
            'Authorization' => "Bearer {$token}",
            'X-Helper-Version' => $version,
        ]);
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
}
