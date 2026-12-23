<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\AllowedEmails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Tests\TestCase;

class AllowListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_ignores_case_and_spaces_and_an_empty_one_allows_nobody(): void
    {
        $this->allowOnly(' Ana@Example.com', 'rui@example.com');
        $this->assertTrue(app(AllowedEmails::class)->allows('ana@example.com'));
        $this->assertTrue(app(AllowedEmails::class)->allows('RUI@example.com '));
        $this->assertFalse(app(AllowedEmails::class)->allows('eva@example.com'));

        $this->allowOnly('');
        $this->assertFalse(app(AllowedEmails::class)->allows('ana@example.com'));
        $this->assertFalse(app(AllowedEmails::class)->allows(''));
    }

    public function test_an_unlisted_email_cannot_register(): void
    {
        $this->allowOnly('ana@example.com');

        $this->post(route('register.store'), $this->registration('eva@example.com'))->assertSessionHasErrors([
            'email' => 'O email eva@example.com não está autorizado a usar esta aplicação. Peça acesso a quem a gere.',
        ]);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);

        $this->post(route('register.store'), $this->registration('ana@example.com'))->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_an_unlisted_email_cannot_sign_in_with_a_password(): void
    {
        $this->allowOnly('ana@example.com');
        User::factory()->create(['email' => 'eva@example.com']);
        User::factory()->withTwoFactor()->create(['email' => 'rui@example.com']);

        foreach (['eva@example.com', 'rui@example.com'] as $email) {
            $this->post(route('login.store'), ['email' => $email, 'password' => 'password'])
                ->assertSessionHasErrors(['email' => __('access.refused', ['email' => $email])])
                ->assertSessionMissing('login.id');
            $this->assertGuest();
        }
    }

    public function test_a_wrong_password_does_not_reveal_the_list(): void
    {
        $this->allowOnly('ana@example.com');
        User::factory()->create(['email' => 'eva@example.com']);

        $this->post(route('login.store'), ['email' => 'eva@example.com', 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);
    }

    public function test_an_unlisted_email_cannot_sign_in_with_a_passkey(): void
    {
        $this->allowOnly('ana@example.com');

        $allows = fn (string $email): bool => Passkeys::allowsLogin(
            new Request,
            (new Passkey)->setRelation('user', User::factory()->create(['email' => $email])),
        );

        $this->assertTrue($allows('ana@example.com'));
        $this->assertFalse($allows('eva@example.com'));
    }

    public function test_someone_removed_from_the_list_loses_their_session(): void
    {
        $user = User::factory()->create(['email' => 'eva@example.com']);
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $this->allowOnly('ana@example.com');

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['access' => 'O seu email já não está autorizado a usar esta aplicação.']);
        $this->assertGuest();

        $this->actingAs($user)->getJson(route('dashboard'))->assertForbidden();
    }

    public function test_an_account_cannot_change_to_an_unlisted_email(): void
    {
        $this->allowOnly('ana@example.com');
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->actingAs($user)
            ->patch(route('profile.update'), ['name' => 'Ana', 'email' => 'eva@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame('ana@example.com', $user->refresh()->email);
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $email): array
    {
        return [
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
    }
}
