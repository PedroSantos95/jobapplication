<?php

namespace App\Models;

use App\Enums\ApplicationState;
use App\Enums\BatchItemState;
use App\Enums\BatchLeftOut;
use App\Enums\HelperTaskState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One job of a batch, prepared or left out.
 *
 * @property int $id
 * @property int $application_batch_id
 * @property int|null $application_id For a job left out, the one it already had.
 * @property int|null $job_posting_id
 * @property string $job_title
 * @property string $job_company
 * @property BatchLeftOut|null $left_out
 * @property CarbonImmutable|null $later_at When the person put it off in this round of the review.
 * @property-read Application|null $application
 */
#[Fillable(['application_batch_id', 'application_id', 'job_posting_id', 'job_title', 'job_company', 'left_out', 'later_at'])]
class ApplicationBatchItem extends UserOwnedModel
{
    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function state(): BatchItemState
    {
        $application = $this->application;
        $task = $application?->helperTask;

        return match (true) {
            $this->left_out !== null || $application === null => BatchItemState::LeftOut,
            $application->state === ApplicationState::Withdrawn => BatchItemState::Discarded,
            $application->state === ApplicationState::Approved, ! $application->state->isEditable() => BatchItemState::Approved,
            $task?->state === HelperTaskState::Queued => BatchItemState::Waiting,
            $task?->state === HelperTaskState::Running => BatchItemState::Writing,
            // Also when only the last request for another version stopped.
            $application->state === ApplicationState::InReview => BatchItemState::ToReview,
            $task?->state === HelperTaskState::Cancelled => BatchItemState::Cancelled,
            default => BatchItemState::Stopped,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['left_out' => BatchLeftOut::class, 'later_at' => 'datetime'];
    }
}
