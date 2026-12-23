<?php

namespace App\HelperTasks;

use InvalidArgumentException;

/**
 * The task types this installation knows.
 */
class HelperTaskTypes
{
    /** @var array<string, HelperTaskType> */
    private array $types = [];

    public function register(HelperTaskType ...$types): void
    {
        foreach ($types as $type) {
            $this->types[$type->name()] = $type;
        }
    }

    /**
     * @return array<string, HelperTaskType>
     */
    public function all(): array
    {
        return $this->types;
    }

    public function get(string $name): HelperTaskType
    {
        return $this->types[$name] ?? throw new InvalidArgumentException("Unknown helper task type {$name}.");
    }
}
