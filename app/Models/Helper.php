<?php

namespace App\Models;

use App\Enums\AiProvider;
use App\Enums\AiStatus;
use App\Models\Scopes\OwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Str;

/**
 * A computer linked to a person's account. Its token only opens the helper
 * API. Deleting the record ends its access.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property string|null $version The last one it reported.
 * @property CarbonImmutable|null $last_seen_at
 * @property bool $is_paused The person paused it on the computer, as of its last contact.
 * @property array<string, string>|null $ai_status An AiStatus for each AiProvider it reported. Empty for an older helper.
 */
#[Fillable(['name', 'version'])]
#[Hidden(['token_hash'])]
class Helper extends UserOwnedModel
{
    public const string VERSION_PATTERN = '/^\d+\.\d+\.\d+[a-z0-9.+-]*$/Di';

    /** Since this version it deletes its browser profiles once it is removed. */
    private const string FORGETS_SINCE = '0.4.0';

    /** A helper at work asks for tasks at least every 30 seconds. */
    private const int AWAY_AFTER_MINUTES = 2;

    /** A busy helper asks often, and nobody needs more precision than this. */
    private const int SEEN_PRECISION_SECONDS = 15;

    /**
     * Link a helper to the current person. The token is only known now: the
     * database keeps its hash.
     *
     * @return array{self, string}
     */
    public static function link(string $name, ?string $version = null): array
    {
        $token = Str::random(64);
        $helper = new self(['name' => $name, 'version' => $version]);
        $helper->token_hash = self::hash($token);
        $helper->last_seen_at = now();
        $helper->save();

        return [$helper, $token];
    }

    /**
     * Whether the current person has a linked computer, and it takes tasks. A
     * task waits for one that is away, paused or too old.
     *
     * @return 'none'|'away'|'ready'
     */
    public static function availability(): string
    {
        $helpers = self::query()->get();

        return match (true) {
            $helpers->isEmpty() => 'none',
            $helpers->contains(fn (self $helper) => $helper->state() === 'online') => 'ready',
            default => 'away',
        };
    }

    /**
     * Whether it made a request recently enough to count as running.
     */
    public function isWorking(): bool
    {
        return $this->last_seen_at?->gte(now()->subMinutes(self::AWAY_AFTER_MINUTES)) === true;
    }

    /**
     * @return 'online'|'paused'|'outdated'|'offline'
     */
    public function state(): string
    {
        return match (true) {
            ! $this->isWorking() => 'offline',
            $this->isOutdated() => 'outdated',
            $this->is_paused => 'paused',
            default => 'online',
        };
    }

    /**
     * Whether it is too old for this app, which then gives it no tasks.
     */
    public function isOutdated(): bool
    {
        return $this->isOlderThan(config('helper.minimum_version'));
    }

    /**
     * The newest version, when this helper has an older one.
     */
    public function newerVersion(): ?string
    {
        $latest = config('helper.latest_version');

        return $this->isOlderThan($latest) ? $latest : null;
    }

    /**
     * Whether it deletes its browser profiles by itself once it is removed.
     */
    public function forgets(): bool
    {
        return $this->version !== null && ! $this->isOlderThan(self::FORGETS_SINCE);
    }

    private function isOlderThan(string $version): bool
    {
        return $this->version !== null && version_compare($this->version, $version, '<');
    }

    /**
     * The token says who the person is, so this one lookup runs before there
     * is a current user. Everything after it uses the normal scope.
     */
    public static function findByToken(string $token): ?self
    {
        return self::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->with('user')
            ->where('token_hash', self::hash($token))
            ->first();
    }

    /**
     * Note that the helper made a request. A version that is missing or makes
     * no sense leaves the last one in place.
     */
    public function seen(?string $version): void
    {
        if ($version !== null && strlen($version) <= 32 && preg_match(self::VERSION_PATTERN, $version) === 1) {
            $this->version = $version;
        }

        if ($this->last_seen_at === null || $this->last_seen_at->lte(now()->subSeconds(self::SEEN_PRECISION_SECONDS))) {
            $this->last_seen_at = now();
        }

        $this->save();
    }

    /**
     * Note how the AI programs on this computer are. What this app does not
     * know, from a newer helper, is left out.
     *
     * @param  array<array-key, string>  $reported
     * @return list<AiProvider> The ones that can work right now
     */
    public function reportAi(array $reported): array
    {
        $this->ai_status = array_filter(
            $reported,
            fn (string $status, int|string $ai) => AiProvider::tryFrom((string) $ai) !== null && AiStatus::tryFrom($status) !== null,
            ARRAY_FILTER_USE_BOTH,
        );
        $this->save();

        return array_map(AiProvider::from(...), array_keys($this->ai_status, AiStatus::Ready->value, true));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ai_status' => 'array', 'is_paused' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
