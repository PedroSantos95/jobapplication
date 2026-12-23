<?php

namespace App\Enums;

/**
 * Where a task is. `next()` lists every possible change, and
 * `contracts/README.md` explains them.
 */
enum HelperTaskState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case WaitingForUser = 'waiting_for_user';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Queued => [self::Running, self::Cancelled],
            self::Running => [self::Queued, self::WaitingForUser, self::Succeeded, self::Failed, self::Cancelled],
            self::WaitingForUser => [self::Queued, self::Cancelled],
            self::Failed => [self::Queued],
            self::Succeeded, self::Cancelled => [],
        };
    }

    public function canBecome(self $state): bool
    {
        return in_array($state, $this->next(), true);
    }

    /** Whether it can change without the person doing anything. */
    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running], true);
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Cancelled], true);
    }
}
