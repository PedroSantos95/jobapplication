<?php

namespace Tests\Fixtures;

use App\Enums\HelperCapability;
use App\HelperTasks\LinkedInTask;
use App\Models\HelperTask;

/**
 * Stands in for the task types that search and apply on LinkedIn.
 */
class LinkedInProbeTask extends LinkedInTask
{
    /** @var list<array<string, mixed>> */
    public array $applied = [];

    public function name(): string
    {
        return 'linkedin_probe';
    }

    public function capability(): HelperCapability
    {
        return HelperCapability::Browser;
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        $this->applied[] = $result;
    }

    protected function schemaFolder(): string
    {
        return base_path('tests/Fixtures/contracts');
    }
}
