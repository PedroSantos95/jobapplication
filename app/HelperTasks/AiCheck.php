<?php

namespace App\HelperTasks;

use App\Enums\HelperCapability;

/**
 * Asks the person's AI a harmless question, to show the whole path works.
 * Nothing uses the answer.
 */
class AiCheck extends HelperTaskType
{
    public function name(): string
    {
        return 'ai_check';
    }

    public function capability(): HelperCapability
    {
        return HelperCapability::Ai;
    }
}
