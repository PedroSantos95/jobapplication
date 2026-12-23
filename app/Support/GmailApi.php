<?php

namespace App\Support;

use App\Exceptions\GmailFailed;
use App\Exceptions\GmailOutcomeUnknown;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The requests to Google for sending from Gmail. Only GmailAccess and
 * SendApplicationEmail use it. Tokens, addresses and messages never go to the
 * log or into an exception.
 */
class GmailApi
{
    /** It can send, and nothing else. Never ask for one that reads mail. */
    public const string SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public static function isConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * Where the person gives the permission. `offline` and `consent` make
     * Google return a refresh token every time.
     */
    public function authorizationUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => route('gmail.callback'),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
            'state' => $state,
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GmailFailed
     */
    public function exchange(string $code): array
    {
        return $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => route('gmail.callback')]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GmailFailed
     */
    public function refresh(string $refreshToken): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    /**
     * Ends everything the person allowed this Google project to do.
     *
     * @return bool Whether it is certain that the access ended
     */
    public function revoke(string $token): bool
    {
        try {
            $response = $this->http()->asForm()->post('https://oauth2.googleapis.com/revoke', ['token' => $token]);
        } catch (ConnectionException) {
            return false;
        }

        // One that no longer works has nothing left to end.
        return $response->successful() || $response->json('error') === 'invalid_token';
    }

    /**
     * Send once. It never tries again by itself.
     *
     * @param  string  $message  The whole email, as EmailMessage writes it
     * @return string The ID Gmail gave it
     *
     * @throws GmailFailed when it is certain that nothing was sent
     * @throws GmailOutcomeUnknown
     */
    public function send(string $accessToken, string $message): string
    {
        try {
            $response = $this->http()
                ->timeout(60)
                ->withoutRedirecting()
                ->withToken($accessToken)
                ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', [
                    'raw' => rtrim(strtr(base64_encode($message), '+/', '-_'), '='),
                ]);
        } catch (Throwable $exception) {
            throw self::neverConnected($exception) ? GmailFailed::unreachable() : new GmailOutcomeUnknown;
        }

        $id = $response->successful() ? $response->json('id') : null;

        if (is_string($id) && $id !== '') {
            return $id;
        }

        $this->log('send', $response);

        // Only an answer that refuses the request says that nothing was sent.
        throw $response->clientError() ? self::refusal($response) : new GmailOutcomeUnknown;
    }

    /**
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     *
     * @throws GmailFailed
     */
    private function token(array $data): array
    {
        try {
            $response = $this->http()->asForm()->post(self::TOKEN_URL, [
                ...$data,
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
            ]);
        } catch (ConnectionException) {
            throw GmailFailed::unreachable();
        }

        $token = $response->json();

        if ($response->successful() && is_array($token) && is_string($token['access_token'] ?? null)) {
            return $token;
        }

        $this->log('token', $response);

        throw match (true) {
            $response->json('error') === 'invalid_grant' => GmailFailed::accessLost(),
            $response->clientError() && $response->status() !== 429 => GmailFailed::notSetUp(),
            default => GmailFailed::unreachable(),
        };
    }

    private static function refusal(Response $response): GmailFailed
    {
        $reason = self::reason($response);

        return match (true) {
            $response->status() === 401, $reason === 'insufficientPermissions' => GmailFailed::accessLost(),
            $response->status() === 429,
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded'], true) => GmailFailed::googleLimit(),
            $reason === 'accessNotConfigured' => GmailFailed::notSetUp(),
            default => GmailFailed::rejected(),
        };
    }

    private static function reason(Response $response): ?string
    {
        $reason = $response->json('error.errors.0.reason');

        return is_string($reason) ? $reason : null;
    }

    /**
     * Whether it failed before anything of the request could leave.
     */
    private static function neverConnected(Throwable $exception): bool
    {
        return $exception->getPrevious() instanceof ConnectException;
    }

    private function log(string $request, Response $response): void
    {
        $error = $response->json('error');
        $code = is_string($error) ? $error : self::reason($response);

        Log::warning('Gmail refused a request.', [
            'request' => $request,
            'status' => $response->status(),
            // A code of Google, never a sentence that could quote something.
            'code' => $code !== null && preg_match('/^\w{1,64}$/', $code) === 1 ? $code : null,
        ]);
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(5)->timeout(15)->acceptJson();
    }
}
