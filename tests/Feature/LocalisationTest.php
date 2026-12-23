<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

class LocalisationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_stay_in_portuguese_for_an_english_browser(): void
    {
        $this->withHeader('Accept-Language', 'en-GB,en;q=0.9')
            ->get(route('login'))
            ->assertOk()
            ->assertSee('<html lang="pt-PT"', false)
            ->assertSee('<title>Candidaturas</title>', false)
            ->assertDontSee('Laravel');
    }

    public function test_validation_messages_are_in_portuguese(): void
    {
        $this->post(route('register.store'), [])->assertSessionHasErrors([
            'name' => 'O campo nome é obrigatório.',
            'email' => 'O campo email é obrigatório.',
            'password' => 'O campo palavra-passe é obrigatório.',
        ]);
    }

    public function test_failed_sign_in_is_in_portuguese(): void
    {
        $this->post(route('login.store'), ['email' => 'ninguem@example.com', 'password' => 'errada'])
            ->assertSessionHasErrors(['email' => 'O email ou a palavra-passe não estão corretos.']);
    }

    public function test_error_pages_are_in_portuguese(): void
    {
        $this->get('/nao-existe')->assertNotFound()->assertSee('Página não encontrada');
    }

    public function test_verification_email_is_in_portuguese(): void
    {
        $mail = (new VerifyEmail)->toMail(User::factory()->unverified()->create());

        $this->assertSame('Confirme o seu email', $mail->subject);
        $this->assertPortugueseEmail($mail->render()->toHtml());
    }

    public function test_password_reset_email_is_in_portuguese(): void
    {
        $mail = (new ResetPassword('token'))->toMail(User::factory()->create());

        $this->assertSame('Reponha a sua palavra-passe', $mail->subject);
        $this->assertStringContainsString('Esta ligação expira dentro de 60 minutos.', $mail->render()->toHtml());
        $this->assertPortugueseEmail($mail->render()->toHtml());
    }

    public function test_emails_are_sent_as_the_product(): void
    {
        $this->assertSame('Candidaturas', config('mail.from.name'));
    }

    public function test_every_framework_message_has_a_translation(): void
    {
        foreach (['auth', 'pagination', 'passwords', 'validation'] as $file) {
            $english = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $portuguese = require lang_path("pt_PT/{$file}.php");

            $missing = array_diff_key(
                Arr::except(Arr::dot($english), ['custom.attribute-name.rule-name', 'attributes']),
                Arr::dot($portuguese),
            );

            $this->assertSame([], $missing, "lang/pt_PT/{$file}.php misses messages.");
        }
    }

    private function assertPortugueseEmail(string $html): void
    {
        $this->assertStringContainsString('Olá!', $html);
        $this->assertStringContainsString('Com os melhores cumprimentos,', $html);
        $this->assertStringContainsString('Se não conseguir clicar no botão', $html);
        $this->assertStringContainsString('Candidaturas. Todos os direitos reservados.', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }
}
