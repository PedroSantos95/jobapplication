<?php

namespace App\Models;

use App\Enums\LinkedInEvent;
use App\Enums\LinkedInUse;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * What the app knows about a person's use of LinkedIn: whether a computer has
 * a session, whether the work is paused, and the daily limits. The session
 * itself never leaves that computer.
 *
 * @property int $id
 * @property int|null $connected_helper_id The computer with the session. Empty also once that computer is removed.
 * @property CarbonImmutable|null $checked_at When the connection was last checked.
 * @property CarbonImmutable|null $paused_at Until the person says to go on.
 * @property LinkedInEvent|null $pause_reason
 * @property int $searches_per_day
 * @property int $applications_per_day
 * @property string|null $usage_day The day in Lisbon that the two counts below are from.
 * @property int $searches_used
 * @property int $applications_used
 * @property bool $send_without_review Whether an approved application is sent without the person confirming the form.
 * @property int $turn Goes up with each task that starts, so that of two at once only one does.
 */
#[Fillable(['user_id'])]
class LinkedInAccount extends UserOwnedModel
{
    /**
     * The current person's record. Everybody has one, not connected at first.
     */
    public static function current(): self
    {
        $account = self::query()->firstOrCreate(['user_id' => app(CurrentUser::class)->id()]);

        // A new one does not have the defaults of the database yet.
        return $account->wasRecentlyCreated ? $account->refresh() : $account;
    }

    public static function today(): string
    {
        return now('Europe/Lisbon')->toDateString();
    }

    public function isConnected(): bool
    {
        return $this->connected_helper_id !== null;
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function perDay(LinkedInUse $use): int
    {
        // The maximum may have been lowered after the person chose.
        return min($use->maxPerDay(), match ($use) {
            LinkedInUse::Search => $this->searches_per_day,
            LinkedInUse::Application => $this->applications_per_day,
        });
    }

    public function usedToday(LinkedInUse $use): int
    {
        return $this->usage_day !== self::today() ? 0 : match ($use) {
            LinkedInUse::Search => $this->searches_used,
            LinkedInUse::Application => $this->applications_used,
        };
    }

    /** Note the answer of a check on this computer. */
    public function checked(?int $connectedHelperId): void
    {
        $this->forceFill(['connected_helper_id' => $connectedHelperId, 'checked_at' => now()])->save();
    }

    public function record(LinkedInEvent $event, Helper $helper): void
    {
        if ($event->pauses() && ! $this->isPaused()) {
            $this->forceFill(['paused_at' => now(), 'pause_reason' => $event])->save();
        }

        if ($event->endsSession() && $this->connected_helper_id === $helper->id) {
            $this->checked(null);
        }
    }

    public function resume(): void
    {
        $this->forceFill(['paused_at' => null, 'pause_reason' => null])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'paused_at' => 'datetime',
            'pause_reason' => LinkedInEvent::class,
            'send_without_review' => 'boolean',
        ];
    }
}
