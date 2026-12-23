<?php

namespace App\Support;

use App\Enums\HelperTaskState;
use App\Enums\LinkedInUse;
use App\HelperTasks\HelperTaskTypes;
use App\HelperTasks\LinkedInTask;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use Illuminate\Database\Eloquent\Builder;

/**
 * Decides when a LinkedIn task of the current person may be handed out: one
 * at a time, with a pause after each, within the daily limits, not while
 * LinkedIn is paused, and only to the computer that has the session. A task
 * that may not start yet stays in the queue.
 */
class LinkedInLimits
{
    public function __construct(private HelperTaskTypes $types) {}

    public function canStart(LinkedInTask $type, Helper $helper): bool
    {
        return $this->accepts(LinkedInAccount::current(), $type->countsAs(), $helper) && ! $this->isBusy();
    }

    /**
     * Take the turn for a task that was just handed out, and count it unless
     * its type counts later. False when it may not start after all, for
     * example because another computer took the turn first. Run it in the
     * transaction that hands the task out.
     */
    public function start(LinkedInTask $type, HelperTask $task, Helper $helper): bool
    {
        $account = LinkedInAccount::current();
        $use = $type->countsAs();

        if (! $this->accepts($account, $use, $helper) || $this->isBusy($task)) {
            return false;
        }

        return $this->takeTurn($account, $type->countsWhenStarted() ? $use : null, onlyIfNotPaused: $use !== null);
    }

    /**
     * Count one now, for a task that does not count when it starts. False
     * when there is no room for it today, or LinkedIn is paused.
     */
    public function countNow(LinkedInUse $use): bool
    {
        $account = LinkedInAccount::current();

        return ! $account->isPaused()
            && $account->usedToday($use) < $account->perDay($use)
            && $this->takeTurn($account, $use, onlyIfNotPaused: true);
    }

    private function takeTurn(LinkedInAccount $account, ?LinkedInUse $count, bool $onlyIfNotPaused): bool
    {
        $values = ['turn' => $account->turn + 1];

        if ($count !== null) {
            $values += [
                'usage_day' => LinkedInAccount::today(),
                'searches_used' => $account->usedToday(LinkedInUse::Search) + ($count === LinkedInUse::Search ? 1 : 0),
                'applications_used' => $account->usedToday(LinkedInUse::Application) + ($count === LinkedInUse::Application ? 1 : 0),
            ];
        }

        return LinkedInAccount::query()
            ->whereKey($account->id)
            ->where('turn', $account->turn)
            ->when($onlyIfNotPaused, fn (Builder $query) => $query->whereNull('paused_at'))
            ->update($values) === 1;
    }

    private function accepts(LinkedInAccount $account, ?LinkedInUse $use, Helper $helper): bool
    {
        return in_array($account->connected_helper_id, [null, $helper->id], true)
            && ($use === null || (! $account->isPaused() && $account->usedToday($use) < $account->perDay($use)));
    }

    /**
     * Whether a LinkedIn task is running, or stopped too recently.
     */
    private function isBusy(?HelperTask $except = null): bool
    {
        $names = array_keys(array_filter($this->types->all(), fn ($type) => $type instanceof LinkedInTask));

        return HelperTask::query()
            ->whereIn('type', $names)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->where('attempts', '>', 0)
            ->where(fn (Builder $query) => $query
                ->where('state', HelperTaskState::Running)
                ->orWhere('updated_at', '>', now()->subSeconds((int) config('linkedin.pause_seconds'))))
            ->exists();
    }
}
