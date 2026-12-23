<?php

namespace App\Models;

use App\Enums\ApplicationState;
use App\Enums\DraftLanguage;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Applying to one job. It keeps its own copy of the advert, so what happens
 * to the job later does not change it. Created only by PrepareApplication.
 *
 * @property int $id
 * @property int|null $job_posting_id
 * @property string|null $helper_task_id The last request to the AI.
 * @property ApplicationState $state
 * @property DraftLanguage $language The one asked for last.
 * @property string $job_title
 * @property string $job_company
 * @property string|null $job_url
 * @property string $job_description Untrusted plain text, as in JobPosting.
 * @property CarbonImmutable $created_at
 * @property-read HelperTask|null $helperTask
 * @property-read ApplicationApproval|null $approval Changed and checked only by ApplicationApprovals.
 */
#[Fillable([
    'job_posting_id', 'helper_task_id', 'state', 'language', 'job_title', 'job_company', 'job_url', 'job_description',
])]
class Application extends UserOwnedModel
{
    /**
     * @return HasMany<ApplicationDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(ApplicationDraft::class)->orderByDesc('version');
    }

    /**
     * @return HasOne<ApplicationApproval, $this>
     */
    public function approval(): HasOne
    {
        return $this->hasOne(ApplicationApproval::class);
    }

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function helperTask(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class);
    }

    /**
     * Whether the AI has a request for this application to answer.
     */
    public function isBeingWritten(): bool
    {
        return in_array($this->helperTask?->state, [HelperTaskState::Queued, HelperTaskState::Running], true);
    }

    /**
     * Read it again inside a transaction, before changing its texts or its
     * approval. Refused once it was sent.
     *
     * @throws ApplicationRefused
     */
    public function lockForChange(): self
    {
        $application = self::query()->lockForUpdate()->findOrFail($this->id);

        return $application->state->isEditable() ? $application : throw ApplicationRefused::sent();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ApplicationState::class,
            'language' => DraftLanguage::class,
        ];
    }
}
