<?php

namespace App\HelperTasks;

use App\Enums\HelperCapability;
use App\Models\Helper;
use App\Models\HelperTask;
use JsonException;
use Opis\JsonSchema\Validator;
use RuntimeException;

/**
 * A kind of work for the helper. Register each one in AppServiceProvider and
 * put its schemas in `contracts/helper-tasks/<name>/v<version>`.
 */
abstract class HelperTaskType
{
    /** Lower case with underscores. It is stored, so it never changes. */
    abstract public function name(): string;

    abstract public function capability(): HelperCapability;

    /**
     * The version for new tasks. Raise it when a schema changes in a way an
     * older helper or an older task would not fit, and keep the old folder
     * while tasks of that version may exist.
     */
    public function version(): int
    {
        return 1;
    }

    /**
     * Whether tasks of this type may exist now. Asked when a task is created,
     * retried, handed out, renewed, about to submit something and finished. A
     * type that belongs to an integration with a switch answers with that
     * switch. Everything about LinkedIn extends LinkedInTask.
     */
    public function isAllowed(): bool
    {
        return true;
    }

    /**
     * Whether a queued task of this type may be handed to this helper right
     * now. If not, it stays in the queue.
     */
    public function canStart(Helper $helper): bool
    {
        return true;
    }

    /**
     * Runs in the transaction that hands the task out. False undoes it, and
     * the task stays in the queue.
     */
    public function start(HelperTask $task, Helper $helper): bool
    {
        return true;
    }

    /**
     * Whether the person may put a stopped task back in the queue as it is. A
     * type whose input gets old says no, and is asked for again elsewhere.
     */
    public function canBeRepeated(): bool
    {
        return true;
    }

    /**
     * The last check before the helper submits anything. It runs once, in the
     * transaction that records that something may have been submitted. Throw
     * SubmissionRefused to forbid it, which fails the task.
     */
    public function beforeSubmission(HelperTask $task): void {}

    /**
     * Give a result that fits the schema to the domain action that uses it.
     * It runs once, for the person the task belongs to, in the transaction
     * that finishes the task. Throw InvalidHelperTaskResult to refuse it.
     *
     * @param  array<string, mixed>  $result
     */
    public function applyResult(HelperTask $task, array $result): void {}

    /**
     * Keep a piece of the work of a task that is still running. The type needs
     * a `part.json` schema. The same piece may arrive again.
     *
     * @param  array<string, mixed>  $part
     */
    public function applyPart(HelperTask $task, array $part): void {}

    /**
     * @param  'input'|'part'|'result'  $part
     */
    public function accepts(string $part, int $version, mixed $data): bool
    {
        if ($part === 'part' && ! is_file($this->schemaPath($part, $version))) {
            return false;
        }

        return (new Validator)->validate($data, $this->schema($part, $version))->isValid();
    }

    /**
     * @throws JsonException
     */
    private function schema(string $part, int $version): object
    {
        $path = $this->schemaPath($part, $version);
        $schema = json_decode((string) @file_get_contents($path), flags: JSON_THROW_ON_ERROR);

        return is_object($schema) ? $schema : throw new RuntimeException("{$path} is not a schema.");
    }

    private function schemaPath(string $part, int $version): string
    {
        return "{$this->schemaFolder()}/{$this->name()}/v{$version}/{$part}.json";
    }

    protected function schemaFolder(): string
    {
        return base_path('contracts/helper-tasks');
    }
}
