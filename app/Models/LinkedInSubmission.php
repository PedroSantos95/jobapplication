<?php

namespace App\Models;

use App\Enums\LinkedInOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sending one application through LinkedIn: what the form asked, what the
 * person answered, and the form as it was sent. Written only by
 * SubmitOnLinkedIn and TrackApplication.
 *
 * @property int $id
 * @property int $application_id
 * @property int $application_file_id The approved CV that goes in the form.
 * @property string|null $helper_task_id The last visit to the form.
 * @property LinkedInOutcome|null $outcome Of the last visit, once it ended.
 * @property list<array{question: string, kind: string, options: list<string>, required: bool, max_length: int|null, suggestion: list<string>, refused: bool}>|null $questions
 * @property list<array{question: string, kind: string, values: list<string>}>|null $answers Given by the person for this application.
 * @property array{files: list<string>, fields: list<array{question: string, kind: string, values: list<string>, source: string}>}|null $form As filled in by the last visit.
 * @property string|null $confirmed_hash formHash() of what the person confirmed.
 * @property CarbonImmutable|null $permitted_at Since when it may have been submitted. The point of no return.
 * @property CarbonImmutable|null $submitted_at When LinkedIn, or the person, confirmed it.
 * @property-read HelperTask|null $task
 * @property-read ApplicationFile $file
 */
class LinkedInSubmission extends UserOwnedModel
{
    /** Changes when an answer or the CV does. Null before the form is filled in. */
    public function formHash(): ?string
    {
        return $this->form === null ? null : hash('sha256', json_encode([$this->application_file_id, $this->form], JSON_THROW_ON_ERROR));
    }

    /**
     * Whether it may have been submitted and nobody said so yet. Meanwhile the
     * application is `sending`, and nothing else can send it.
     */
    public function isUnsettled(): bool
    {
        return $this->permitted_at !== null && $this->submitted_at === null;
    }

    /** Whether the helper has it, or will. */
    public function isWorking(): bool
    {
        return $this->task?->state->isActive() === true;
    }

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class, 'helper_task_id');
    }

    /**
     * @return BelongsTo<ApplicationFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(ApplicationFile::class, 'application_file_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outcome' => LinkedInOutcome::class,
            'questions' => 'encrypted:array',
            'answers' => 'encrypted:array',
            'form' => 'encrypted:array',
            'permitted_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }
}
