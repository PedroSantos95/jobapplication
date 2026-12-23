<?php

namespace App\HelperTasks;

use App\Actions\SaveApplicationDraft;
use App\Enums\HelperCapability;
use App\Models\HelperTask;

/**
 * Writes a CV, a letter and an email for one job. PrepareApplication asks for
 * it, and SaveApplicationDraft checks and keeps the answer.
 */
class TailorApplication extends HelperTaskType
{
    public const string NAME = 'tailor_application';

    /** The file in `resources/prompts/tailor_application` for new tasks. */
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
        app(SaveApplicationDraft::class)->handle($task, $result);
    }
}
