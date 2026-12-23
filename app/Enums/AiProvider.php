<?php

namespace App\Enums;

/**
 * The AI programs a helper can run, each with the person's own plan.
 */
enum AiProvider: string
{
    case Claude = 'claude';
    case Codex = 'codex';

    public function label(): string
    {
        return __("ai.name.{$this->value}");
    }
}
