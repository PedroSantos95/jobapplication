<?php

namespace Tests\Fixtures;

use App\Enums\HelperCapability;
use App\HelperTasks\HelperTaskType;
use App\Models\HelperTask;
use Closure;

/**
 * A task type whose switch, version and action a test controls.
 */
class ProbeTask extends HelperTaskType
{
    public bool $allowed = true;

    public int $version = 1;

    /** @var list<array<string, mixed>> */
    public array $applied = [];

    /** Runs after each result is noted. */
    public ?Closure $then = null;

    public function __construct(private HelperCapability $capability) {}

    public function name(): string
    {
        return "{$this->capability->value}_probe";
    }

    public function capability(): HelperCapability
    {
        return $this->capability;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        $this->applied[] = $result;

        if ($this->then !== null) {
            ($this->then)($task);
        }
    }

    protected function schemaFolder(): string
    {
        return base_path('tests/Fixtures/contracts');
    }
}
