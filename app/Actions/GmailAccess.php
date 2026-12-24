<?php

namespace App\Actions;

use App\Exceptions\GmailFailed;
use App\Models\GmailConnection;
use App\Support\GmailApi;
use Carbon\CarbonInterface;

/**
 * The only place that keeps, reads and ends the person's permission to send
 * from their Gmail. It has nothing to do with signing in with Google.
 */
class GmailAccess
{
    public function __construct(private GmailApi $gmail) {}

    public function connection(): ?GmailConnection
    {
        return GmailConnection::query()->first();
    }

    /**
     * @return 'unavailable'|'none'|'lost'|'ready'
     */
    public function status(): string
    {
        $connection = $this->connection();

        return match (true) {
            ! GmailApi::isConfigured() => 'unavailable',
            $connection === null => 'none',
            $connection->lost_at !== null => 'lost',
            default => 'ready',
        };
    }

    /**
     * @param  string  $code  What Google sent back with the person
     * @return bool False when they did not give the permission
     *
     * @throws GmailFailed
     */
    public function connect(string $code): bool
    {
        $token = $this->gmail->exchange($code);
        $scopes = explode(' ', (string) ($token['scope'] ?? ''));

        if (! in_array(GmailApi::SCOPE, $scopes, true) || blank($token['refresh_token'] ?? null)) {
            return false;
        }

        GmailConnection::query()->updateOrCreate([], [
            'refresh_token' => $token['refresh_token'],
            ...$this->access($token),
            'connected_at' => now(),
            'lost_at' => null,
        ]);

        return true;
    }

    /**
     * Forget the tokens, whatever Google answers.
     *
     * @return bool Whether it is certain that Google ended the access too
     */
    public function disconnect(): bool
    {
        $connection = $this->connection();
        $token = $connection?->refresh_token;
        $revoked = $token === null || $this->gmail->revoke($token);
        $connection?->delete();

        return $revoked;
    }

    /**
     * End the permission, and forget the tokens only once it is certain that
     * Google ended it too. Otherwise it can be tried again.
     */
    public function end(): bool
    {
        $connection = $this->connection();

        if ($connection?->refresh_token !== null && ! $this->gmail->revoke($connection->refresh_token)) {
            return false;
        }

        $connection?->delete();

        return true;
    }

    /**
     * A token that works now.
     *
     * @param  bool  $renew  Even if the one there is has not expired
     *
     * @throws GmailFailed
     */
    public function token(bool $renew = false): string
    {
        $connection = $this->connection() ?? throw GmailFailed::notConnected();
        $refreshToken = $connection->refresh_token;

        if ($connection->lost_at !== null || $refreshToken === null) {
            throw GmailFailed::accessLost();
        }

        // With time to spare for sending.
        if (! $renew && $connection->access_token !== null && $connection->access_expires_at?->isAfter(now()->addMinutes(2))) {
            return $connection->access_token;
        }

        try {
            $token = $this->gmail->refresh($refreshToken);
        } catch (GmailFailed $failed) {
            if ($failed->reason === 'access_lost') {
                $this->lose($refreshToken);
            }

            throw $failed;
        }

        $access = $this->access($token);
        $connection->update($access);

        return $access['access_token'];
    }

    /**
     * Google no longer accepts it. The record stays, to tell the person.
     *
     * @param  string|null  $refreshToken  The refused one, in case the person connected again meanwhile
     */
    public function lose(?string $refreshToken = null): void
    {
        $connection = $this->connection();

        if ($connection !== null && ($refreshToken === null || $connection->refresh_token === $refreshToken)) {
            $connection->update(['refresh_token' => null, 'access_token' => null, 'access_expires_at' => null, 'lost_at' => now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $token
     * @return array{access_token: string, access_expires_at: CarbonInterface}
     */
    private function access(array $token): array
    {
        return [
            'access_token' => (string) $token['access_token'],
            'access_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 0)),
        ];
    }
}
