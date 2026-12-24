<?php

namespace App\HelperTasks;

use App\Actions\FillApplicationForm;
use App\Enums\HelperCapability;
use App\Exceptions\SubmissionRefused;
use App\Models\HelperTask;

/**
 * Fills in the application form of a company and leaves it open for the
 * person, who submits it.
 */
class FillForm extends HelperTaskType
{
    public const string NAME = 'fill_form';

    public function name(): string
    {
        return self::NAME;
    }

    public function capability(): HelperCapability
    {
        return HelperCapability::Browser;
    }

    /** It starts again from the application, with what is approved then. */
    public function canBeRepeated(): bool
    {
        return false;
    }

    /** Whatever a helper asks, this one never submits. */
    public function beforeSubmission(HelperTask $task): void
    {
        throw SubmissionRefused::neverSubmits();
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        app(FillApplicationForm::class)->finish($task, $result);
    }
}
