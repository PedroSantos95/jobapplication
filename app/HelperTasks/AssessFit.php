<?php

namespace App\HelperTasks;

use App\Actions\SaveFitAssessments;
use App\Enums\HelperCapability;
use App\Models\HelperTask;

/**
 * Finds the requirements of one or more jobs and the facts that answer them.
 * RequestFitAssessments asks for it, and SaveFitAssessments checks the answer
 * and works out the score.
 */
class AssessFit extends HelperTaskType
{
    public const string NAME = 'assess_fit';

    /** The file in `resources/prompts/assess_fit` for new tasks. */
    public const int PROMPT_VERSION = 1;

    public function name(): string
    {
        return self::NAME;
    }

    public function capability(): HelperCapability
    {
        return HelperCapability::Ai;
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        app(SaveFitAssessments::class)->handle($task, $result);
    }
}
