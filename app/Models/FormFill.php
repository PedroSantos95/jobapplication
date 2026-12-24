<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last time the helper filled in the form of a company for an application.
 * It says nothing about sending: only the person knows. Written only by
 * FillApplicationForm.
 *
 * @property int $id
 * @property int $application_id
 * @property int $application_draft_id The approved version that went in the form.
 * @property string|null $helper_task_id
 * @property array{outcome: string, service: string|null, captcha: bool, files: list<string>, filled: list<array{question: string, source: string}>, left: list<array{question: string, required: bool}>}|null $result Once the helper ended. The questions are untrusted text.
 * @property-read HelperTask|null $task
 */
class FormFill extends UserOwnedModel
{
    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class, 'helper_task_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => 'encrypted:array'];
    }
}
