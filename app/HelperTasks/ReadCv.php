<?php

namespace App\HelperTasks;

use App\Actions\SaveCareerProposals;
use App\Enums\HelperCapability;
use App\Models\HelperTask;

/**
 * Finds the facts of a career in the text of a CV. StartCareerImport asks for
 * it, and SaveCareerProposals checks and keeps the answer.
 */
class ReadCv extends HelperTaskType
{
    public const string NAME = 'read_cv';

    /** The file in `resources/prompts/read_cv` for new tasks. */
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
        app(SaveCareerProposals::class)->handle($task, $result);
    }
}
