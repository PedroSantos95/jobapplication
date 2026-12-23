<?php

namespace App\Models;

use App\Enums\ApplicationState;
use App\Enums\DraftLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
     * @return BelongsTo<HelperTask, $this>
     */
    public function helperTask(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class);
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
