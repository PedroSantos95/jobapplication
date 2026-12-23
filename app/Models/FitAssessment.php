<?php

namespace App\Models;

use App\Enums\FitRecommendation;
use App\Support\FitRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How well one job fits the profile, as both were when it was asked. Created
 * by RequestFitAssessments and completed by SaveFitAssessments. A new request
 * adds a new one.
 *
 * @phpstan-import-type Rules from FitRules
 *
 * @phpstan-type Requirement array{text: string, quote: string|null, importance: string, status: string, fact_ids: list<string>}
 * @phpstan-type Question array{text: string, quote: string|null}
 *
 * @property int $id
 * @property int $job_posting_id
 * @property string|null $helper_task_id
 * @property string $profile_version See CareerProfile::version().
 * @property string $advert_hash See JobPosting::advertHash().
 * @property int $prompt_version
 * @property Rules $rules What the fixed rules found.
 * @property CarbonImmutable|null $assessed_at Null until the AI answers.
 * @property int|null $score From 0 to 100. Null when the advert asks for nothing that can be compared.
 * @property FitRecommendation|null $recommendation
 * @property array{requirements: list<Requirement>, questions: list<Question>}|null $result
 * @property array<string, array{kind: string, parent_id: string|null, data: array<string, mixed>}>|null $facts A copy of the facts cited in the result, by ID.
 * @property string|null $provider
 * @property string|null $model
 * @property-read HelperTask|null $helperTask
 * @property-read JobPosting $job
 */
#[Fillable([
    'job_posting_id', 'helper_task_id', 'profile_version', 'advert_hash', 'prompt_version', 'rules', 'assessed_at',
    'score', 'recommendation', 'result', 'facts', 'provider', 'model',
])]
class FitAssessment extends UserOwnedModel
{
    /**
     * @return BelongsTo<JobPosting, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function helperTask(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class);
    }

    /**
     * Whether the profile or the advert changed since.
     */
    public function isOutdated(string $profileVersion, JobPosting $job): bool
    {
        return $this->profile_version !== $profileVersion || $this->advert_hash !== $job->advertHash();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'assessed_at' => 'datetime',
            'recommendation' => FitRecommendation::class,
            'result' => 'array',
            'facts' => 'array',
        ];
    }
}
