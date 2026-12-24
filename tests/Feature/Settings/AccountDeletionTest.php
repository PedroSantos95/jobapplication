<?php

namespace Tests\Feature\Settings;

use App\Actions\DeleteAccount;
use App\Models\Helper;
use App\Models\JobFeed;
use App\Models\User;
use App\Support\CurrentUser;
use App\Support\LinkedInIntegration;
use App\Support\PersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\PersonalRecords;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $rui;

    private JobFeed $feed;

    private int $google = 200;

    /** @var array<string, string> */
    private array $googleSays = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/revoke' => fn () => Http::response($this->googleSays, $this->google)]);
        $this->travelTo('2027-01-15 12:00:00');
        [$this->ana, $this->rui] = $this->createTwoUsers();
        $this->feed = PersonalRecords::sharedJobs();
        PersonalRecords::fill($this->ana, $this->feed, 'ana');
        PersonalRecords::fill($this->rui, $this->feed, 'rui');
        $this->actingAs($this->ana);
    }

    public function test_everything_of_the_person_goes_and_nothing_else(): void
    {
        $before = $this->everythingElse();
        $this->assertNotEmpty($this->tracesOf($this->ana, 'ana'));
        // Shared, and the same job for everybody.
        $this->assertSame(2, DB::table('job_postings')->whereNull('user_id')->whereNotNull('group_id')->count());

        $this->deleteIt()->assertRedirect(route('login'))->assertSessionHas('status', __('delete_account.done'));

        $this->assertGuest();
        $this->assertSame([], $this->tracesOf($this->ana, 'ana'));
        $this->assertSame($before, $this->everythingElse());
        $this->assertSame(['career-imports/'.$this->rui->id.'/rui.pdf', 'data-exports/'.$this->rui->id.'/rui.zip'], Storage::disk('local')->allFiles());
        // The change stays on record, without a name.
        $this->assertSame([null, $this->rui->id], DB::table('app_setting_changes')->orderBy('id')->pluck('changed_by')->all());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['token'] === 'segredo-refresh-ana');
    }

    public function test_when_google_fails_nobody_uses_the_account_and_it_is_finished_later(): void
    {
        $this->google = 503;
        [$helper, $token] = app(CurrentUser::class)->run($this->ana, fn () => Helper::link('Portátil'));
        $email = $this->ana->email;

        $this->deleteIt()->assertRedirect(route('login'))->assertSessionHas('status', __('delete_account.finishing'));

        // Only what ending the permission needs is left.
        $left = DB::table('users')->find($this->ana->id);
        $this->assertSame(["{$this->ana->id}@deleted.invalid", '', null, null], [$left->email, $left->name, $left->password, $left->google_id]);
        $this->assertDatabaseHas('gmail_connections', ['user_id' => $this->ana->id]);
        $this->assertDatabaseMissing('helpers', ['user_id' => $this->ana->id]);
        $this->assertSame([], Storage::disk('local')->allFiles("career-imports/{$this->ana->id}"));

        // No way in: not the password, not a session still open, not the helper.
        $this->post(route('login.store'), ['email' => $email, 'password' => 'password']);
        $this->assertGuest();
        $this->actingAs($this->ana->fresh())->get(route('data-exports.show'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->withToken($token)->postJson('api/helper/v1/tasks/next', ['capabilities' => ['ai']])->assertUnauthorized();

        // The email is free, and the new account is another one.
        $new = User::factory()->create(['email' => $email]);

        $this->artisan('accounts:finish-deleting')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $this->ana->id]);

        $this->google = 200;
        $this->artisan('accounts:finish-deleting');
        $this->assertSame([], $this->tracesOf($this->ana, 'ana', $email));
        $this->assertModelExists($new);
        $this->assertModelExists($this->rui);

        // Again changes nothing.
        $before = $this->everythingElse();
        $this->artisan('accounts:finish-deleting');
        $this->assertTrue(app(DeleteAccount::class)->handle($this->ana));
        $this->assertSame($before, $this->everythingElse());
    }

    public function test_access_that_the_person_already_ended_at_google_does_not_hold_it_back(): void
    {
        $this->google = 400;
        $this->googleSays = ['error' => 'invalid_token'];

        $this->deleteIt()->assertSessionHas('status', __('delete_account.done'));
        $this->assertModelMissing($this->ana);
    }

    public function test_a_file_that_stays_is_tried_again(): void
    {
        Exceptions::fake();
        $disk = Storage::disk('local');
        $stuck = \Mockery::mock($disk)->makePartial();
        $stuck->shouldReceive('deleteDirectory')->andReturnFalse();
        Storage::set('local', $stuck);

        $this->assertFalse(app(DeleteAccount::class)->handle($this->ana));
        $this->assertDatabaseHas('users', ['id' => $this->ana->id]);
        Exceptions::assertReportedCount(2);

        Storage::set('local', $disk);
        $this->artisan('accounts:finish-deleting');
        $this->assertSame([], $this->tracesOf($this->ana, 'ana'));
    }

    public function test_it_needs_the_word_and_the_password(): void
    {
        foreach ([
            'confirmation' => ['confirmation' => 'sim', 'password' => 'password'],
            'password' => ['confirmation' => 'ELIMINAR', 'password' => 'errada'],
        ] as $field => $data) {
            $this->from(route('account-deletion.show'))->delete(route('account-deletion.destroy'), $data)
                ->assertRedirect(route('account-deletion.show'))->assertSessionHasErrors($field);
        }

        $this->delete(route('account-deletion.destroy'))->assertSessionHasErrors(['confirmation', 'password']);
        $this->assertNotNull($this->ana->fresh()?->password);
        $this->assertDatabaseCount('career_profiles', 2);

        $this->deleteIt(' eliminar ')->assertSessionHasNoErrors();
        $this->assertModelMissing($this->ana);
    }

    public function test_a_guest_deletes_nothing(): void
    {
        $this->post(route('logout'));

        $this->deleteIt()->assertRedirect(route('login'));
        $this->assertDatabaseCount('users', 2);
    }

    public function test_the_page_says_what_goes_and_which_helpers_forget_by_themselves(): void
    {
        app(CurrentUser::class)->run($this->ana, fn () => Helper::query()->forceCreate(['name' => 'Antigo', 'token_hash' => 'x', 'version' => '0.3.0']));

        $this->get(route('account-deletion.show'))->assertInertia(fn (Assert $page) => $page
            ->component('settings/DeleteAccount')
            ->where('groups', ['account', 'profile', 'jobs', 'applications', 'answers', 'gmail', 'helper', 'switched_off', 'exports'])
            ->where('gmail_connected', true)
            ->has('helpers', 2)
            ->where('helpers.0', fn ($helper) => $helper['name'] === 'Antigo' && $helper['forgets'] === false)
            ->where('helpers.1.forgets', true));

        app(LinkedInIntegration::class)->turnOn($this->rui);
        $this->get(route('account-deletion.show'))->assertInertia(fn (Assert $page) => $page->where('groups.7', 'linkedin'));
    }

    private function deleteIt(string $word = 'ELIMINAR'): TestResponse
    {
        return $this->delete(route('account-deletion.destroy'), ['confirmation' => $word, 'password' => 'password']);
    }

    /**
     * Where the database and the files still name the person: their ID in any
     * column that points to them, their email, or their mark in any text.
     *
     * @return list<string>
     */
    private function tracesOf(User $user, string $mark, ?string $email = null): array
    {
        $traces = [];
        $owners = ['users' => 'id', ...array_map(fn (array $entry) => $entry[0], PersonalData::TABLES)];

        foreach (array_column(Schema::getTables(), 'name') as $table) {
            foreach (DB::table($table)->get() as $row) {
                $row = (array) $row;
                $isTheirs = isset($row['user_id']) && $row['user_id'] === $user->id
                    || isset($owners[$table]) && $row[$owners[$table]] === $user->id;
                // A new account may have the same email.
                $isNamed = preg_match("/\\b{$mark}\\b/", implode("\n", $row)) === 1
                    || $email === null && in_array($user->email, $row, true);

                if ($isTheirs || $isNamed) {
                    $traces[] = $table;
                }
            }
        }

        foreach (Storage::disk('local')->allFiles() as $file) {
            if (str_contains($file, "/{$user->id}/") || str_contains((string) Storage::disk('local')->get($file), $mark)) {
                $traces[] = $file;
            }
        }

        return $traces;
    }

    /**
     * Every row that is not of Ana.
     *
     * @return array<string, string>
     */
    private function everythingElse(): array
    {
        $rows = [];

        foreach (array_column(Schema::getTables(), 'name') as $table) {
            if (in_array($table, ['app_setting_changes', 'cache', 'cache_locks'], true)) {
                continue;
            }

            $query = DB::table($table);

            if (Schema::hasColumn($table, 'user_id')) {
                $query->where(fn ($query) => $query->where('user_id', '!=', $this->ana->id)->orWhereNull('user_id'));
            } elseif ($table === 'users') {
                $query->where('id', '!=', $this->ana->id);
            } elseif ($table === 'password_reset_tokens') {
                $query->where('email', '!=', $this->ana->email);
            }

            $rows[$table] = $query->get()->toJson();
        }

        return $rows;
    }
}
