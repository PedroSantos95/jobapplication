<?php

namespace App\Models;

use App\Enums\AiProvider;
use App\Enums\HelperCapability;
use App\Enums\HelperTaskExecutor;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Support\Carbon;
use LogicException;
use stdClass;

/**
 * Work for the person's desktop helper. Created and changed only by
 * HelperTaskQueue.
 *
 * The input and the result hold personal data. They are encrypted, so they do
 * not reach the logs with a failed query, and deleted after a set period.
 *
 * @property string $id
 * @property string $type
 * @property int $version The version of the type's schemas.
 * @property HelperCapability $capability
 * @property HelperTaskExecutor $executor
 * @property HelperTaskState $state
 * @property stdClass|null $input Empty once deleted.
 * @property stdClass|null $result
 * @property AiProvider|null $ai_provider The AI the person chose, and the only one that may answer. Empty when it needs none.
 * @property string|null $ai_model
 * @property string|null $error_code
 * @property int $attempts How many times it was handed out. The number names the current lease.
 * @property int $max_attempts
 * @property int|null $helper_id
 * @property Carbon|null $lease_expires_at Set only while running.
 * @property Carbon|null $submission_started_at Since when something may have been submitted.
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Hidden(['input', 'result'])]
class HelperTask extends UserOwnedModel
{
    use HasUlids;

    protected static function booted(): void
    {
        parent::booted();

        static::updating(function (self $task): void {
            throw new LogicException(sprintf('Change tasks only through %s.', HelperTaskQueue::class));
        });
    }

    public function mayHaveSubmitted(): bool
    {
        return $this->submission_started_at !== null;
    }

    public function canRetry(): bool
    {
        return $this->state !== HelperTaskState::Running
            && $this->state->canBecome(HelperTaskState::Queued)
            && $this->getRawOriginal('input') !== null;
    }

    public function canCancel(): bool
    {
        return $this->state->canBecome(HelperTaskState::Cancelled);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_provider' => AiProvider::class,
            'capability' => HelperCapability::class,
            'executor' => HelperTaskExecutor::class,
            'state' => HelperTaskState::class,
            'input' => 'encrypted:object',
            'result' => 'encrypted:object',
            'lease_expires_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
