<?php

namespace Tests\Feature;

use App\Actions\ApplicationApprovals;
use App\Actions\SendApplicationEmail;
use App\Enums\ApplicationState;
use App\Enums\EmailOutcome;
use App\Models\Application;
use App\Models\ApplicationEmail;
use App\Models\ApplicationFile;
use App\Models\GmailConnection;
use App\Support\EmailMessage;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\ApplicationTestCase;

class GmailTest extends ApplicationTestCase
{
    private const string SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    /** @var list<mixed> What the fake Gmail answers next, the last one again and again */
    private array $sendAnswers = [];

    /** @var list<string> */
    private array $messages = [];

    private mixed $tokenAnswer;

    private mixed $revokeAnswer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => 'fake-id', 'services.google.client_secret' => 'fake-secret']);
        $this->sendAnswers = [Http::response(['id' => 'gmail-1'])];
        $this->tokenAnswer = Http::response([
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600, 'scope' => self::SCOPE,
        ]);
        $this->revokeAnswer = Http::response();
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => fn (Request $request) => value($this->tokenAnswer, $request),
            'oauth2.googleapis.com/revoke' => fn (Request $request) => value($this->revokeAnswer, $request),
            'gmail.googleapis.com/*' => function (Request $request) {
                $this->messages[] = (string) base64_decode(strtr($request['raw'], '-_', '+/'));

                return value(count($this->sendAnswers) > 1 ? array_shift($this->sendAnswers) : $this->sendAnswers[0], $request);
            },
        ]);
    }

    public function test_only_the_permission_to_send_is_asked_for_apart_from_sign_in(): void
    {
        $target = (string) $this->get(route('gmail.connect'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/', $target);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertSame([self::SCOPE, 'offline', route('gmail.callback')], [$query['scope'], $query['access_type'], $query['redirect_uri']]);
        $this->assertArrayNotHasKey('include_granted_scopes', $query);

        parse_str((string) parse_url((string) $this->get(route('google.redirect'))->headers->get('Location'), PHP_URL_QUERY), $signIn);
        $this->assertStringNotContainsString('gmail', $signIn['scope']);
    }

    public function test_connecting_keeps_encrypted_tokens_that_never_reach_the_page(): void
    {
        $this->connect()->assertRedirect(route('gmail.show'))->assertInertiaFlash('toast.message', 'Gmail ligado.');

        $connection = GmailConnection::query()->sole();
        $this->assertSame(['refresh-1', 'access-1'], [$connection->refresh_token, $connection->access_token]);
        $stored = json_encode(DB::table('gmail_connections')->sole(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('refresh-1', $stored);
        $this->assertStringNotContainsString('access-1', $stored);

        $this->get(route('gmail.show'))
            ->assertInertia(fn (Assert $page) => $page->where('status', 'ready')->where('connected_at', '2027-01-15T12:00:00.000000Z'))
            ->assertDontSee('refresh-1')
            ->assertDontSee('access-1');
    }

    public function test_a_wrong_state_or_a_refusal_connects_nothing(): void
    {
        $this->get(route('gmail.callback', ['code' => 'code', 'state' => '']))->assertInertiaFlash('toast.type', 'error');

        $this->get(route('gmail.connect'));
        $this->get(route('gmail.callback', ['code' => 'code', 'state' => 'other']))->assertInertiaFlash('toast.type', 'error');

        $state = $this->startConnecting();
        $this->get(route('gmail.callback', ['error' => 'access_denied', 'state' => $state]))->assertInertiaFlash('toast.type', 'error');
        // It works once.
        $this->get(route('gmail.callback', ['code' => 'code', 'state' => $state]))->assertInertiaFlash('toast.type', 'error');
        Http::assertNothingSent();

        foreach ([
            Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'openid']),
            Http::response(['access_token' => 'a', 'expires_in' => 3600, 'scope' => self::SCOPE]),
            Http::response(['error' => 'invalid_grant'], 400),
            Http::failedConnection(),
        ] as $answer) {
            $this->tokenAnswer = $answer;
            $this->connect()->assertInertiaFlash('toast.type', 'error');
        }

        $this->assertDatabaseCount('gmail_connections', 0);
    }

    public function test_connecting_from_an_application_goes_back_to_it(): void
    {
        $application = $this->approved();

        $this->connect($application)->assertRedirect(route('applications.email', $application));

        $this->actingAs($this->other)->get(route('gmail.connect', ['application' => $application->id]))->assertNotFound();
    }

    public function test_nothing_is_offered_without_the_settings_of_google(): void
    {
        config(['services.google.client_id' => null]);
        $application = $this->approved();

        $this->get(route('gmail.connect'))->assertNotFound();
        $this->get(route('gmail.callback'))->assertNotFound();
        $this->get(route('gmail.show'))->assertInertia(fn (Assert $page) => $page->where('status', 'unavailable'));
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page->where('can_email', false));
    }

    public function test_the_screen_shows_the_email_and_only_suggests_the_address(): void
    {
        $this->job->update(['description' => 'Envie para RH@empresa.example ou rh@empresa.example. Não use isto@ nem a@b.']);
        $application = $this->approved();
        $this->connect();

        $this->get(route('applications.email', $application))->assertInertia(fn (Assert $page) => $page
            ->component('applications/Email')
            ->where('version', 1)
            ->where('subject', 'Candidatura: Programadora')
            ->where('message', fn (string $message) => str_contains($message, "Segue a candidatura.\n\n") && str_ends_with($message, "\nAna Exemplo"))
            ->where('files.0.document', 'cv')
            ->where('files.1.document', 'letter')
            ->where('suggestions', ['rh@empresa.example'])
            ->where('gmail', 'ready')
            ->where('left_today', 20));
        Http::assertSentCount(1);
    }

    public function test_an_approved_application_is_sent_with_its_files(): void
    {
        $application = $this->connected();
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page->where('can_email', true));

        $this->submit($application)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('applications.show', $application))
            ->assertInertiaFlash('toast.message', 'Candidatura enviada.');

        [$message] = $this->sentMessages();
        [$headers, $body] = explode("\r\n\r\n", $message, 2);
        $this->assertStringContainsString('To: rh@empresa.example', $headers);
        $this->assertStringContainsString('Subject: Candidatura: Programadora', $headers);
        $this->assertStringContainsString('Segue a candidatura.', quoted_printable_decode($body));
        $files = ApplicationFile::query()->orderBy('id')->get();
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertStringContainsString(chunk_split(base64_encode($file->contents())), $body."\r\n");
            $this->assertStringContainsString($file->name, $message);
        }

        $email = ApplicationEmail::query()->sole();
        $this->assertSame([EmailOutcome::Sent, 'gmail-1', 'rh@empresa.example'], [$email->outcome, $email->gmail_message_id, $email->recipient]);
        $event = $application->refresh()->events->last();
        $this->assertSame(
            [ApplicationState::Sent, 'sent', 'gmail', 'email', '2027-01-15 12:00:00'],
            [$application->state, $event?->to_state->value, $event?->source->value, $event?->sent_via?->value, $event?->occurred_at->toDateTimeString()],
        );
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('can_email', false)
            ->where('email.outcome', 'sent')
            ->where('email.recipient', 'rh@empresa.example')
            ->where('email.started_at', '2027-01-15T12:00:00.000000Z')
            ->where('email.files', $files->map(fn (ApplicationFile $file) => ['document' => $file->document->value, 'name' => $file->name])->all())
            ->where('email.needs_check', false));
    }

    public function test_a_repeated_request_sends_nothing_more(): void
    {
        $application = $this->connected();
        // The second click arrives while Gmail is still answering the first.
        $this->sendAnswers = [function () use ($application) {
            $this->submit($application)->assertInertiaFlash('toast.type', 'error');

            return Http::response(['id' => 'gmail-1']);
        }];

        $this->submit($application)->assertSessionHasNoErrors();
        $this->submit($application)->assertInertiaFlash('toast.message', 'A candidatura já foi enviada e não pode mudar.');
        $this->get(route('applications.email', $application))->assertRedirect(route('applications.show', $application));

        $this->assertCount(1, $this->sentMessages());
        $this->assertDatabaseCount('application_emails', 1);
    }

    public function test_the_recipient_must_be_one_address_and_confirmed(): void
    {
        $application = $this->connected();

        foreach (['', 'rh', 'rh@empresa.example, b@empresa.example', "rh@empresa.example\r\nBcc: b@empresa.example", 'Rita <rh@empresa.example>', str_repeat('a', 250).'@empresa.example'] as $recipient) {
            $this->submit($application, ['recipient' => $recipient])->assertSessionHasErrors('recipient');
        }
        $this->submit($application, ['confirmed' => false])->assertSessionHasErrors(['confirmed' => 'Confirme o destinatário antes de enviar.']);

        $this->assertSame([], $this->sentMessages());
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
    }

    public function test_only_the_approved_version_the_person_saw_is_sent(): void
    {
        $application = $this->connected();
        $draft = $application->drafts()->sole();
        $content = $draft->content;

        // Changed behind the approval.
        $changed = $content;
        $changed['cv']['summary'][0]['text'] = 'Outra coisa.';
        $draft->update(['content' => $changed]);
        $this->submit($application)->assertInertiaFlash('toast.message', 'Só uma versão aprovada pode ser enviada. Aprove-a primeiro.');
        $this->get(route('applications.email', $application))->assertRedirect(route('applications.show', $application));
        $draft->update(['content' => $content]);

        // Changed by the person, and then approved in another tab.
        $newer = $draft->replicate()->fill(['version' => 2, 'content' => $changed]);
        $newer->save();
        $this->submit($application)->assertInertiaFlash('toast.type', 'error');
        app(ApplicationApprovals::class)->approve($application, 2);
        $this->submit($application)->assertInertiaFlash('toast.message', 'Há uma versão mais recente desta candidatura. Nada foi alterado.');

        $this->assertSame([], $this->sentMessages());
        $this->assertDatabaseCount('application_emails', 0);
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
        $this->submit($application, ['version' => 2])->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
    }

    public function test_a_line_break_in_the_subject_adds_no_header(): void
    {
        $answer = $this->answer(...);
        $application = $this->approved(function () use ($answer): array {
            $result = $answer();
            $result['email']['subject'] = "Candidatura\r\nBcc: outra@empresa.example\u{2028}X-Extra: 1";

            return $result;
        });
        $this->connect();

        $this->submit($application)->assertSessionHasNoErrors();

        [$headers] = explode("\r\n\r\n", $this->sentMessages()[0], 2);
        $this->assertDoesNotMatchRegularExpression('/^(Bcc|X-Extra):/mi', $headers);
        $this->assertSame(
            'Candidatura Bcc: outra@empresa.example X-Extra: 1',
            EmailMessage::subject($application->drafts()->sole()),
        );
    }

    public function test_when_nothing_was_sent_it_can_be_tried_again(): void
    {
        $application = $this->connected();
        $error = fn (string $reason) => ['error' => ['code' => 403, 'errors' => [['reason' => $reason]]]];

        foreach ([
            [Http::response([], 429), 'google_limit'],
            [Http::response($error('userRateLimitExceeded'), 403), 'google_limit'],
            [Http::response($error('accessNotConfigured'), 403), 'not_set_up'],
            [Http::response($error('invalidArgument'), 400), 'rejected'],
            [$this->connectionProblem(ConnectException::class), 'unreachable'],
        ] as [$answer, $reason]) {
            $this->sendAnswers = [$answer];
            $this->submit($application)->assertSessionHasErrors(['send' => __("gmail.error.{$reason}")]);
            $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
            $this->assertSame(EmailOutcome::NotSent, ApplicationEmail::query()->latest('id')->firstOrFail()->outcome);
        }

        $this->sendAnswers = [Http::response(['id' => 'gmail-2'])];
        $this->submit($application)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
    }

    public function test_an_unknown_result_is_never_tried_again_and_waits_for_the_person(): void
    {
        $application = $this->connected();

        foreach ([
            $this->connectionProblem(NetworkTimeoutException::class),
            $this->connectionProblem(NetworkException::class),
            Http::response('', 503),
            Http::response('not json'),
        ] as $index => $answer) {
            $this->sendAnswers = [$answer];
            $this->submit($application)->assertSessionHasNoErrors()->assertRedirect(route('applications.show', $application));

            $this->assertCount($index + 1, $this->sentMessages());
            $this->assertSame(ApplicationState::Sending, $application->refresh()->state);
            $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
                ->where('email.needs_check', true)
                ->where('application.next_states', []));

            // Not even when asked.
            $this->submit($application)->assertInertiaFlash('toast.type', 'error');
            $this->assertCount($index + 1, $this->sentMessages());

            $this->settle($application, false);
            $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
        }

        $this->submit($application);
        $this->travel(10)->minutes();
        $this->settle($application, true);

        $event = $application->refresh()->events->last();
        $this->assertSame([ApplicationState::Sent, 'user', '2027-01-15 12:00:00'], [$application->state, $event?->source->value, $event?->occurred_at->toDateTimeString()]);
        $this->settle($application, false);
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
    }

    public function test_an_interrupted_attempt_waits_for_the_person_only_after_a_while(): void
    {
        $application = $this->connected();
        $this->sendAnswers = [Http::response('', 503)];
        $this->submit($application);
        // As if the server had stopped before Gmail answered.
        $email = ApplicationEmail::query()->sole();
        $email->update(['outcome' => EmailOutcome::Sending]);

        $this->settle($application, false);
        $this->assertSame(ApplicationState::Sending, $application->refresh()->state);

        $this->travel(6)->minutes();
        $this->assertTrue($email->refresh()->needsCheck());
        $this->settle($application, false);
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
    }

    public function test_an_old_token_is_renewed_and_a_refused_one_once(): void
    {
        $application = $this->connected();
        $this->travel(2)->hours();
        $this->tokenAnswer = Http::response(['access_token' => 'access-2', 'expires_in' => 3600]);
        $this->sendAnswers = [Http::response([], 401), Http::response(['id' => 'gmail-1'])];

        $this->submit($application)->assertSessionHasNoErrors();

        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
        $this->assertSame(['refresh-1', 'access-2'], [GmailConnection::query()->sole()->refresh_token, GmailConnection::query()->sole()->access_token]);
        // Connecting, the old one and the refused one.
        $this->assertCount(3, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/token')));
    }

    public function test_removed_access_is_explained_and_can_be_connected_again(): void
    {
        $application = $this->connected();
        $this->sendAnswers = [Http::response([], 401)];
        $this->tokenAnswer = Http::response(['error' => 'invalid_grant'], 400);

        $this->submit($application)->assertSessionHasErrors(['send' => 'A Google deixou de aceitar a autorização e nada foi enviado. Volte a ligar o Gmail.']);

        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);
        $this->assertNull(GmailConnection::query()->sole()->refresh_token);
        $this->get(route('applications.email', $application))->assertInertia(fn (Assert $page) => $page->where('gmail', 'lost'));

        $this->tokenAnswer = Http::response(['access_token' => 'access-3', 'refresh_token' => 'refresh-3', 'expires_in' => 3600, 'scope' => self::SCOPE]);
        $this->sendAnswers = [Http::response(['id' => 'gmail-1'])];
        $this->connect($application);
        $this->submit($application)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
    }

    public function test_a_daily_limit_counts_the_day_in_lisbon(): void
    {
        config(['gmail.daily_limit' => 2]);
        $application = $this->connected();
        $this->pastEmail($application, EmailOutcome::Sent, '2027-01-15 00:00:00');
        $this->pastEmail($application, EmailOutcome::Sent, '2027-01-14 23:59:59');
        $this->pastEmail($application, EmailOutcome::NotSent, '2027-01-15 10:00:00');
        $this->assertSame(1, app(SendApplicationEmail::class)->sentToday());

        $this->pastEmail($application, EmailOutcome::Unknown, '2027-01-15 11:00:00');
        $this->submit($application)->assertSessionHasErrors(['send' => 'Chegou ao limite de 2 emails por dia. Pode enviar mais amanhã.']);
        $this->assertSame([], $this->sentMessages());
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);

        $this->travelTo('2027-01-16 00:00:01');
        $this->submit($application)->assertSessionHasNoErrors();
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_disconnecting_ends_the_access_and_deletes_the_tokens(): void
    {
        foreach ([[Http::response(), 'success'], [Http::response(['error' => 'invalid_token'], 400), 'success'], [Http::response('', 500), 'warning'], [Http::failedConnection(), 'warning']] as [$answer, $toast]) {
            $this->connect();
            $this->revokeAnswer = $answer;
            $this->delete(route('gmail.destroy'))->assertRedirect(route('gmail.show'))->assertInertiaFlash('toast.type', $toast);
            $this->assertDatabaseCount('gmail_connections', 0);
        }

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/revoke') && $request['token'] === 'refresh-1');
        $application = $this->approved();
        $this->submit($application)->assertSessionHasErrors(['send' => __('gmail.error.not_connected')]);
    }

    public function test_deleting_the_account_ends_the_access(): void
    {
        $this->connect();

        $this->deleteAccount($this->user);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/revoke') && $request['token'] === 'refresh-1');
        $this->assertDatabaseCount('gmail_connections', 0);
    }

    public function test_another_person_uses_neither_the_connection_nor_the_application(): void
    {
        $application = $this->connected();
        $this->sendAnswers = [Http::response('', 503)];
        $this->submit($application);
        $this->actingAs($this->other);

        $this->get(route('gmail.show'))->assertInertia(fn (Assert $page) => $page->where('status', 'none')->where('connected_at', null));
        $this->get(route('applications.email', $application))->assertNotFound();
        $this->submit($application)->assertNotFound();
        $this->settle($application, true)->assertNotFound();
        $this->delete(route('gmail.destroy'));
        $this->assertSame(0, ApplicationEmail::query()->count());

        $this->actingAs($this->user);
        $this->assertSame('refresh-1', GmailConnection::query()->sole()->refresh_token);
        $this->assertSame(ApplicationState::Sending, $application->refresh()->state);

        // With an application of their own, the other person still needs their own Gmail.
        $sent = count($this->sentMessages());
        $this->settle($application, false);
        DB::table('gmail_connections')->update(['user_id' => $this->other->id]);
        $this->submit($application)->assertSessionHasErrors(['send' => __('gmail.error.not_connected')]);
        $this->assertCount($sent, $this->sentMessages());
    }

    public function test_the_log_has_no_personal_data(): void
    {
        $application = $this->connected();
        Log::spy();
        $this->sendAnswers = [Http::response(['error' => ['message' => 'rh@empresa.example access-1', 'errors' => [['reason' => 'rh@empresa.example']]]], 400)];

        $this->submit($application);

        Log::shouldHaveReceived('warning')->once()->with('Gmail refused a request.', ['request' => 'send', 'status' => 400, 'code' => null]);
    }

    private function startConnecting(?Application $application = null): string
    {
        $target = (string) $this->get(route('gmail.connect', $application === null ? [] : ['application' => $application->id]))->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    private function connect(?Application $application = null): TestResponse
    {
        return $this->get(route('gmail.callback', ['code' => 'code', 'state' => $this->startConnecting($application)]));
    }

    /**
     * @param  (Closure(): array<string, mixed>)|null  $answer
     */
    private function approved(?Closure $answer = null): Application
    {
        $application = $this->ask();
        $this->finish($answer === null ? $this->answer() : $answer())->assertOk();
        $this->post(route('applications.approve', $application), ['version' => 1]);

        return $application->refresh();
    }

    private function connected(): Application
    {
        $application = $this->approved();
        $this->connect();

        return $application;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(Application $application, array $data = []): TestResponse
    {
        return $this->post(route('applications.send', $application), [
            'version' => 1, 'recipient' => 'rh@empresa.example', 'confirmed' => true, ...$data,
        ]);
    }

    private function settle(Application $application, bool $sent): TestResponse
    {
        return $this->post(route('applications.settle', $application), ['sent' => $sent]);
    }

    private function pastEmail(Application $application, EmailOutcome $outcome, string $startedAt): void
    {
        ApplicationEmail::create([
            'application_id' => $application->id, 'application_draft_id' => $application->drafts()->sole()->id,
            'recipient' => 'rh@empresa.example', 'files' => [], 'outcome' => $outcome, 'started_at' => $startedAt,
        ]);
    }

    /**
     * @param  class-string<NetworkException>  $kind
     * @return Closure(): never
     */
    private function connectionProblem(string $kind): Closure
    {
        // Laravel wraps what Guzzle throws.
        return fn () => throw new $kind('Fake', new PsrRequest('POST', 'https://gmail.googleapis.com'));
    }

    /**
     * @return list<string> The emails that went to Gmail, as text
     */
    private function sentMessages(): array
    {
        return $this->messages;
    }
}
