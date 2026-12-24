<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => 'fake-id', 'services.google.client_secret' => 'fake-secret']);
        $this->allowOnly('ana@example.com', 'rui@example.com');
    }

    public function test_google_is_only_asked_for_name_email_and_profile(): void
    {
        $target = $this->get(route('google.redirect'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/', (string) $target);
        parse_str((string) parse_url((string) $target, PHP_URL_QUERY), $query);
        $this->assertSame('openid profile email', $query['scope']);
        $this->assertSame(route('google.callback'), $query['redirect_uri']);
        $this->assertNotEmpty($query['state']);
        $this->assertArrayNotHasKey('access_type', $query);
    }

    public function test_an_allowed_person_gets_an_account_and_lands_on_the_dashboard(): void
    {
        $this->comeBackAs('Ana@Example.com')->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('ana@example.com', $user->email);
        $this->assertSame('Pessoa Exemplo', $user->name);
        $this->assertSame('google-1', $user->google_id);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($user->hasPassword());

        $this->get(route('dashboard'))->assertOk();

        // The same person again uses the same account.
        $this->post(route('logout'));
        $this->comeBackAs('ana@example.com');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_unlisted_email_is_refused_and_gets_no_account(): void
    {
        $this->comeBackAs('eva@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['access' => __('access.refused', ['email' => 'eva@example.com'])]);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_unverified_google_email_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        foreach ([false, 'false', null] as $verified) {
            $this->comeBackAs('ana@example.com', verified: $verified)
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors(['access' => __('google.unverified')]);
            $this->comeBackAs('rui@example.com', verified: $verified);
        }

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertNull($user->refresh()->google_id);
    }

    public function test_a_verified_google_email_is_linked_to_the_existing_account(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com', 'name' => 'Ana']);

        $this->comeBackAs('ana@example.com')->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('google-1', $user->google_id);
        $this->assertSame('Ana', $user->name);
        $this->assertTrue(Hash::check('password', (string) $user->password));
    }

    public function test_linking_an_unproven_account_removes_the_access_of_whoever_registered_it(): void
    {
        $user = User::factory()->unverified()->withTwoFactor()->create(['email' => 'ana@example.com']);
        DB::table('sessions')->insert(['id' => 'squatter', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->comeBackAs('ana@example.com')->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($user->hasPassword());
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication());
        $this->assertDatabaseMissing('sessions', ['id' => 'squatter']);

        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => 'ana@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
    }

    public function test_an_account_keeps_its_first_google_account(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $user->forceFill(['google_id' => 'google-9'])->save();

        $this->comeBackAs('ana@example.com')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['access' => __('google.other_account')]);

        $this->assertGuest();
        $this->assertSame('google-9', $user->refresh()->google_id);
    }

    public function test_a_linked_account_whose_email_left_the_list_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'eva@example.com']);
        $user->forceFill(['google_id' => 'google-1'])->save();

        $this->comeBackAs('ana@example.com')->assertSessionHasErrors('access');

        $this->assertGuest();
    }

    public function test_two_factor_authentication_still_applies(): void
    {
        $user = User::factory()->withTwoFactor()->create(['email' => 'ana@example.com']);

        $this->comeBackAs('ana@example.com')->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_cancelling_or_failing_at_google_goes_back_to_the_login(): void
    {
        $this->get(route('google.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['access' => __('google.failed')]);

        Socialite::fake('google', fn () => throw new InvalidStateException);
        $this->get(route('google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['access' => __('google.failed')]);

        $this->assertGuest();
    }

    public function test_an_account_without_a_password_confirms_with_google(): void
    {
        $this->comeBackAs('ana@example.com');
        $this->get(route('security.edit'))->assertOk();

        $this->travel(4)->hours();
        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
        $this->get(route('account-deletion.show'))->assertRedirect(route('password.confirm'));
        $this->delete(route('account-deletion.destroy'), ['confirmation' => 'ELIMINAR'])->assertRedirect(route('password.confirm'));
        $this->put(route('user-password.update'), ['password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse(User::sole()->hasPassword());

        $this->comeBackAs('rui@example.com', id: 'google-2')
            ->assertRedirect(route('password.confirm'))
            ->assertSessionHasErrors(['access' => __('google.confirm_mismatch')]);
        $this->assertDatabaseCount('users', 1);

        $this->comeBackAs('ana@example.com');
        $this->put(route('user-password.update'), ['password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(User::sole()->hasPassword());
    }

    public function test_an_account_without_a_password_can_be_deleted(): void
    {
        $this->comeBackAs('ana@example.com');

        // Having signed in some time ago is not enough.
        $this->travel(11)->minutes();
        $this->delete(route('account-deletion.destroy'), ['confirmation' => 'ELIMINAR'])->assertRedirect(route('password.confirm'));
        $this->assertDatabaseCount('users', 1);

        $this->comeBackAs('ana@example.com');
        $this->get(route('account-deletion.show'))->assertOk();
        $this->delete(route('account-deletion.destroy'))->assertSessionHasErrors('confirmation');
        $this->delete(route('account-deletion.destroy'), ['confirmation' => 'ELIMINAR'])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_google_is_hidden_until_it_is_configured(): void
    {
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canUseGoogle', true));

        config(['services.google.client_secret' => '']);

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canUseGoogle', false));
        $this->get(route('google.redirect'))->assertNotFound();
        $this->get(route('google.callback'))->assertNotFound();
    }

    /**
     * Finish the trip to Google as this person.
     */
    private function comeBackAs(string $email, string $id = 'google-1', mixed $verified = true): TestResponse
    {
        Socialite::fake('google', (new GoogleUser)
            ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])
            ->map(['id' => $id, 'name' => 'Pessoa Exemplo', 'email' => $email]));

        return $this->get(route('google.callback'));
    }
}
