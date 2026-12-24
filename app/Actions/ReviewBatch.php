<?php

namespace App\Actions;

use App\Enums\BatchItemState;
use App\Models\Application;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * The order in which the person goes through the finished applications of a
 * batch. What they put off comes back only in the next round, so a round
 * always ends.
 */
class ReviewBatch
{
    /**
     * The first one to look at. When only those put off are left, a new round
     * starts with them.
     */
    public function start(ApplicationBatch $batch): ?Application
    {
        $toReview = $this->toReview($batch);

        if ($this->inThisRound($toReview)->isEmpty()) {
            $batch->items()->whereKey($toReview->modelKeys())->update(['later_at' => null]);
        }

        return $this->next($batch);
    }

    /**
     * The next one of this round, or null at its end.
     */
    public function next(ApplicationBatch $batch): ?Application
    {
        return $this->inThisRound($this->toReview($batch))->first()?->application;
    }

    /**
     * Put this one off, and return the next.
     */
    public function later(ApplicationBatch $batch, Application $application): ?Application
    {
        $batch->items()->where('application_id', $application->id)->whereNull('left_out')->update(['later_at' => now()]);

        return $this->next($batch);
    }

    /**
     * What to open after this one was edited. The new text still needs a
     * decision, so it comes back in the next round, or stays when it was the
     * last one.
     */
    public function edited(ApplicationBatch $batch, Application $application): Application
    {
        $isLast = $this->inThisRound($this->toReview($batch))->where('application_id', '!=', $application->id)->isEmpty();

        return $isLast ? $application : $this->later($batch, $application) ?? $application;
    }

    /**
     * How many are still to see in this round.
     */
    public function remaining(ApplicationBatch $batch): int
    {
        return $this->inThisRound($this->toReview($batch))->count();
    }

    /**
     * @return Collection<int, ApplicationBatchItem>
     */
    private function toReview(ApplicationBatch $batch): Collection
    {
        return $batch->items()
            ->with(['application:id,user_id,state,helper_task_id', 'application.helperTask:id,user_id,state'])
            ->get()
            ->filter(fn (ApplicationBatchItem $item) => $item->state() === BatchItemState::ToReview);
    }

    /**
     * @param  Collection<int, ApplicationBatchItem>  $items
     * @return Collection<int, ApplicationBatchItem>
     */
    private function inThisRound(Collection $items): Collection
    {
        return $items->whereNull('later_at');
    }
}
