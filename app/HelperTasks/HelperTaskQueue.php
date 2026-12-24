<?php

namespace App\HelperTasks;

use App\Enums\AiProvider;
use App\Enums\HelperCapability;
use App\Enums\HelperTaskExecutor;
use App\Enums\HelperTaskState;
use App\Exceptions\HelperTaskNotAllowed;
use App\Exceptions\InvalidHelperTaskResult;
use App\Exceptions\SubmissionRefused;
use App\Models\AiPause;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The only place that creates and changes helper tasks. It works on the tasks
 * of the current person.
 *
 * Every change goes through `move()` or `keep()`, which only write when the
 * task is still as it was read. Of two requests at once, one wins and the
 * other gets false or null.
 */
class HelperTaskQueue
{
    /** The columns that say who holds a task and what may be done with it. */
    private const array GUARDED = ['state', 'attempts', 'lease_expires_at', 'submission_started_at'];

    public function __construct(private HelperTaskTypes $types, private CurrentUser $currentUser) {}

    /**
     * @param  array<string, mixed>  $input  Must fit the input schema of the type
     * @param  AiProvider|null  $ai  The AI for this task. Without one, the default of the person
     *
     * @throws HelperTaskNotAllowed
     */
    public function add(string $type, array $input, ?AiProvider $ai = null): HelperTask
    {
        $definition = $this->types->get($type);
        $this->ensureAllowed($definition);

        // Through JSON, so what is checked is exactly what the helper receives.
        $data = json_decode(json_encode((object) $input, JSON_THROW_ON_ERROR));

        if (! $definition->accepts('input', $definition->version(), $data)) {
            // Says nothing about the values, which are personal data.
            throw new InvalidArgumentException("The input does not fit the schema of {$type}.");
        }

        $task = new HelperTask;
        $task->forceFill([
            'type' => $type,
            'version' => $definition->version(),
            'capability' => $definition->capability(),
            'ai_provider' => $definition->capability() === HelperCapability::Ai ? $ai ?? $this->currentUser->ai() : null,
            'executor' => HelperTaskExecutor::Helper,
            'state' => HelperTaskState::Queued,
            'input' => $data,
            'attempts' => 0,
            'max_attempts' => $this->maxAttempts(),
        ])->save();

        return $task;
    }

    /**
     * Hand the oldest task this helper can run to it, or null.
     *
     * @param  list<HelperCapability>  $capabilities  What the helper can use right now
     * @param  array<string, list<int>>  $versions  The versions it knows of each task type
     * @param  list<AiProvider>  $ais  The AIs it can use right now. Older helpers only knew Claude
     */
    public function claim(Helper $helper, array $capabilities, array $versions, array $ais = [AiProvider::Claude]): ?HelperTask
    {
        $this->releaseExpired();
        $this->cancelNotAllowed();
        $paused = AiPause::query()->active()->get()->map(fn (AiPause $pause) => $pause->ai_provider)->all();
        $ais = array_filter($ais, fn (AiProvider $ai) => ! in_array($ai, $paused, true));

        $types = array_filter(
            $this->types->all(),
            fn (HelperTaskType $type) => in_array($type->capability(), $capabilities, true)
                && ($versions[$type->name()] ?? []) !== []
                && $type->isAllowed()
                && $type->canStart($helper),
        );

        while ($types !== []) {
            $task = HelperTask::query()
                ->where('state', HelperTaskState::Queued)
                ->where('executor', HelperTaskExecutor::Helper)
                ->where(fn (Builder $query) => $query->whereNull('ai_provider')->orWhereIn('ai_provider', $ais))
                ->where(function (Builder $query) use ($types, $versions): void {
                    foreach ($types as $name => $type) {
                        $query->orWhere(fn (Builder $query) => $query
                            ->where('type', $name)
                            ->whereIn('version', $versions[$name]));
                    }
                })
                ->oldest('id')
                ->first();

            if ($task === null) {
                return null;
            }

            if ($this->handOut($task, $types[$task->type], $helper)) {
                return $task;
            }

            // Another request was faster, so this may no longer be possible.
            $types = array_filter($types, fn (HelperTaskType $type) => $type->canStart($helper));
        }

        return null;
    }

    private function handOut(HelperTask $task, HelperTaskType $type, Helper $helper): bool
    {
        DB::beginTransaction();

        try {
            $taken = $this->move($task, HelperTaskState::Running, [
                'attempts' => $task->attempts + 1,
                'helper_id' => $helper->id,
                'lease_expires_at' => $this->leaseEnd(),
                'error_code' => null,
            ]) && $type->start($task, $helper);

            $taken ? DB::commit() : DB::rollBack();

            return $taken;
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }
    }

    /**
     * Keep a running task for longer. False means the helper must stop it.
     */
    public function renew(HelperTask $task, Helper $helper, int $attempt): bool
    {
        return $this->holds($task, $helper, $attempt)
            && $this->allowedOrStopped($task)
            // Two renewals at once are both right, as long as one was written.
            && ($this->keep($task, ['lease_expires_at' => $this->leaseEnd()]) || $this->holds($task, $helper, $attempt));
    }

    /**
     * The helper asks this right before it submits anything. From a yes on,
     * the task is never retried unless the person says so. False means the
     * helper must not submit. The type has the last word, once.
     */
    public function startSubmission(HelperTask $task, Helper $helper, int $attempt): bool
    {
        if ($task->capability !== HelperCapability::Browser
            || ! $this->holds($task, $helper, $attempt)
            || ! $this->allowedOrStopped($task)) {
            return false;
        }

        // It asks again when the first yes did not get there.
        if ($task->mayHaveSubmitted()) {
            return $this->keep($task, ['lease_expires_at' => $this->leaseEnd()]);
        }

        try {
            return DB::transaction(function () use ($task): bool {
                if (! $this->keep($task, ['lease_expires_at' => $this->leaseEnd(), 'submission_started_at' => now()])) {
                    return false;
                }

                $this->types->get($task->type)->beforeSubmission($task);

                return true;
            });
        } catch (SubmissionRefused $refused) {
            $this->move($task->refresh(), HelperTaskState::Failed, ['error_code' => $refused->reason]);

            return false;
        } catch (Throwable $exception) {
            throw $this->withoutData($task->refresh(), $exception);
        }
    }

    /**
     * Apply a piece of the work now, so it stays whatever becomes of the task.
     * One that does not fit the schema fails the task.
     */
    public function keepPart(HelperTask $task, Helper $helper, int $attempt, mixed $part): bool
    {
        if (! $this->holds($task, $helper, $attempt) || ! $this->allowedOrStopped($task)) {
            return false;
        }

        $type = $this->types->get($task->type);

        if (! $part instanceof stdClass || ! $type->accepts('part', $task->version, $part)) {
            $this->failInvalid($task);

            return false;
        }

        try {
            DB::transaction(fn () => $type->applyPart($task, $this->toArray($part)));
        } catch (Throwable $exception) {
            throw $this->withoutData($task, $exception);
        }

        return true;
    }

    /**
     * Check, store and apply a result. True when the task has succeeded with
     * it, now or by an earlier copy of the same request. When false, the
     * state tells a refused result from an invalid one, which fails the task.
     *
     * @param  array{provider?: string|null, model?: string|null}  $ai  What answered, when the helper says so
     */
    public function complete(HelperTask $task, Helper $helper, int $attempt, mixed $result, array $ai = []): bool
    {
        if ($this->alreadyCompleted($task, $helper, $attempt, $result)) {
            return true;
        }

        if (! $this->holds($task, $helper, $attempt)) {
            return false;
        }

        // What was submitted before a switch went off is still recorded.
        if (! $task->mayHaveSubmitted() && ! $this->allowedOrStopped($task)) {
            return false;
        }

        $type = $this->types->get($task->type);
        $answeredBy = $ai['provider'] ?? null;
        // Nobody but the person changes the AI, not even the helper.
        $isOther = $task->ai_provider !== null && $answeredBy !== null && $answeredBy !== $task->ai_provider->value;

        if ($isOther || ! $result instanceof stdClass || ! $type->accepts('result', $task->version, $result)) {
            $this->failInvalid($task);

            return false;
        }

        try {
            $completed = DB::transaction(function () use ($task, $type, $result, $ai): bool {
                // First, so only one of two equal requests applies the result.
                if (! $this->move($task, HelperTaskState::Succeeded, [
                    'result' => $result,
                    'ai_model' => $ai['model'] ?? null,
                ])) {
                    return false;
                }

                $type->applyResult($task, $this->toArray($result));

                return true;
            });
        } catch (InvalidHelperTaskResult) {
            $this->failInvalid($task->refresh());

            return false;
        } catch (Throwable $exception) {
            $task->refresh();

            throw $this->withoutData($task, $exception);
        }

        return $completed || $this->alreadyCompleted($task, $helper, $attempt, $result);
    }

    /**
     * The helper gives up a task: back to the queue, failed, or waiting for
     * the person. Once something may have been submitted it always waits.
     *
     * @param  int|null  $resumesIn  After a plan limit, the seconds until it resets, when the AI said so
     */
    public function stop(HelperTask $task, Helper $helper, int $attempt, HelperTaskState $to, string $errorCode, ?int $resumesIn = null): bool
    {
        if (! $this->holds($task, $helper, $attempt)) {
            return false;
        }

        return $errorCode === 'ai_limit' && $task->ai_provider !== null
            ? $this->waitForLimit($task, $task->ai_provider, $resumesIn)
            : $this->giveUp($task, $to, $errorCode);
    }

    /**
     * The person knows better when their plan can be used again.
     */
    public function resumeAi(AiProvider $ai): void
    {
        AiPause::query()->where('ai_provider', $ai)->delete();
    }

    /**
     * Every task shares the plan, so all those for this AI wait with this one,
     * which goes first when it resumes. A limit is not a failure of the task
     * and does not use up its attempts.
     */
    private function waitForLimit(HelperTask $task, AiProvider $ai, ?int $resumesIn): bool
    {
        return DB::transaction(function () use ($task, $ai, $resumesIn): bool {
            if (! $this->move($task, HelperTaskState::Queued, ['error_code' => 'ai_limit', 'max_attempts' => $task->max_attempts + 1])) {
                return false;
            }

            AiPause::query()->updateOrCreate(['ai_provider' => $ai], [
                'resumes_at' => now()->addSeconds($resumesIn ?? 60 * (int) config('helper.limit_retry_minutes')),
                'is_guess' => $resumesIn === null,
            ]);

            return true;
        });
    }

    public function canRetry(HelperTask $task): bool
    {
        // The page also lists tasks of types that no longer exist.
        $type = $this->types->all()[$task->type] ?? null;

        return $task->canRetry() && $type?->isAllowed() === true && $type->canBeRepeated();
    }

    /**
     * Put a failed or waiting task back in the queue, for the person.
     *
     * @param  AiProvider|null  $ai  Another AI, when the person wants one
     *
     * @throws HelperTaskNotAllowed
     */
    public function retry(HelperTask $task, ?AiProvider $ai = null): bool
    {
        if (! $task->canRetry() || ! $this->types->get($task->type)->canBeRepeated()) {
            return false;
        }

        $this->ensureAllowed($this->types->get($task->type));

        return $this->move($task, HelperTaskState::Queued, [
            'max_attempts' => $task->attempts + $this->maxAttempts(),
            'error_code' => null,
            'submission_started_at' => null,
            ...($ai === null ? [] : ['ai_provider' => $ai]),
        ]);
    }

    /**
     * Give a task that is not running to another AI, for the person. One that
     * stopped goes back to the queue.
     *
     * @throws HelperTaskNotAllowed
     */
    public function changeAi(HelperTask $task, AiProvider $ai): bool
    {
        if ($task->ai_provider === null) {
            return false;
        }

        if ($task->state !== HelperTaskState::Queued) {
            return $this->retry($task, $ai);
        }

        // These codes are about the AI that stopped, so they are not true of another.
        $blamesOld = $task->ai_provider !== $ai && str_starts_with((string) $task->error_code, 'ai_');

        return $this->keep($task, ['ai_provider' => $ai, ...($blamesOld ? ['error_code' => null] : [])]);
    }

    public function cancel(HelperTask $task, ?string $errorCode = null): bool
    {
        return $task->canCancel()
            && $this->move($task, HelperTaskState::Cancelled, ['error_code' => $errorCode]);
    }

    /**
     * Take back the tasks of helpers that disappeared.
     */
    public function releaseExpired(): void
    {
        HelperTask::query()
            ->where('state', HelperTaskState::Running)
            ->where('lease_expires_at', '<=', now())
            ->get()
            ->each(fn (HelperTask $task) => $this->giveUp($task, HelperTaskState::Queued, 'helper_lost'));
    }

    /**
     * Take back what a helper is doing, because the person removes it.
     */
    public function releaseHeldBy(Helper $helper): void
    {
        HelperTask::query()
            ->where('state', HelperTaskState::Running)
            ->where('helper_id', $helper->id)
            ->get()
            ->each(fn (HelperTask $task) => $this->giveUp($task, HelperTaskState::Queued, 'helper_removed'));
    }

    /**
     * Cancel the queued tasks of every type that is switched off.
     */
    public function cancelNotAllowed(): void
    {
        $refused = array_filter($this->types->all(), fn (HelperTaskType $type) => ! $type->isAllowed());

        if ($refused === []) {
            return;
        }

        HelperTask::query()
            ->where('state', HelperTaskState::Queued)
            ->whereIn('type', array_keys($refused))
            ->get()
            ->each(fn (HelperTask $task) => $this->cancel($task, 'not_allowed'));
    }

    /**
     * Delete the input and result of tasks nobody touched for a while. One
     * that never ran is cancelled, because it can no longer run.
     */
    public function deleteOldData(): void
    {
        $old = fn () => HelperTask::query()
            ->where('updated_at', '<=', now()->subDays((int) config('helper.keep_data_days')));

        $old()->where('state', HelperTaskState::Queued)
            ->get()
            ->each(fn (HelperTask $task) => $this->move($task, HelperTaskState::Cancelled, [
                'error_code' => 'expired',
                'input' => null,
            ]));

        // One conditional write, so a task retried meanwhile keeps its input.
        $old()->whereNotIn('state', [HelperTaskState::Queued, HelperTaskState::Running])
            ->where(fn (Builder $query) => $query->whereNotNull('input')->orWhereNotNull('result'))
            ->update(['input' => null, 'result' => null]);
    }

    private function giveUp(HelperTask $task, HelperTaskState $to, string $errorCode): bool
    {
        if ($task->mayHaveSubmitted()) {
            $to = HelperTaskState::WaitingForUser;
            $errorCode = 'may_have_submitted';
        } elseif ($to === HelperTaskState::Queued && $task->attempts >= $task->max_attempts) {
            $to = HelperTaskState::Failed;
        }

        return $this->move($task, $to, ['error_code' => $errorCode]);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(stdClass $data): array
    {
        return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true);
    }

    /** The original may quote the result, so it must not reach the logs. */
    private function withoutData(HelperTask $task, Throwable $exception): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Applying the result of helper task %s (%s) failed with %s at %s:%d.',
            $task->id,
            $task->type,
            $exception::class,
            basename($exception->getFile()),
            $exception->getLine(),
        ));
    }

    private function failInvalid(HelperTask $task): void
    {
        if ($task->state === HelperTaskState::Running) {
            $this->move($task, HelperTaskState::Failed, ['error_code' => 'invalid_result']);
        }
    }

    private function holds(HelperTask $task, Helper $helper, int $attempt): bool
    {
        return $task->state === HelperTaskState::Running
            && $task->helper_id === $helper->id
            && $task->attempts === $attempt
            && $task->lease_expires_at?->isFuture() === true;
    }

    private function alreadyCompleted(HelperTask $task, Helper $helper, int $attempt, mixed $result): bool
    {
        return $task->state === HelperTaskState::Succeeded
            && $task->helper_id === $helper->id
            && $task->attempts === $attempt
            && $task->result !== null
            && json_encode($task->result) === json_encode($result);
    }

    /**
     * Stops a running task whose type was switched off. If it may already
     * have submitted something, the person has to check.
     */
    private function allowedOrStopped(HelperTask $task): bool
    {
        if ($this->types->get($task->type)->isAllowed()) {
            return true;
        }

        $task->mayHaveSubmitted()
            ? $this->giveUp($task, HelperTaskState::WaitingForUser, 'may_have_submitted')
            : $this->cancel($task, 'not_allowed');

        return false;
    }

    private function ensureAllowed(HelperTaskType $type): void
    {
        if (! $type->isAllowed()) {
            throw new HelperTaskNotAllowed("Helper tasks of type {$type->name()} are switched off.");
        }
    }

    /**
     * Change the state, if that is possible and nobody changed the task since
     * it was read.
     *
     * @param  array<string, mixed>  $values
     */
    private function move(HelperTask $task, HelperTaskState $to, array $values = []): bool
    {
        if (! $task->state->canBecome($to)) {
            throw new LogicException("A {$task->state->value} helper task cannot become {$to->value}.");
        }

        return $this->write($task, [
            'lease_expires_at' => null,
            ...$values,
            'state' => $to,
            'finished_at' => $to->isFinished() ? now() : null,
        ]);
    }

    /**
     * Change a task without changing its state.
     *
     * @param  array<string, mixed>  $values
     *
     * @phpstan-impure  The task is read again when it could not be written
     */
    private function keep(HelperTask $task, array $values): bool
    {
        return $this->write($task, $values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function write(HelperTask $task, array $values): bool
    {
        $unchanged = HelperTask::query()->whereKey($task->id);

        foreach (self::GUARDED as $column) {
            $unchanged->where($column, $task->getRawOriginal($column));
        }

        if (($values['state'] ?? null) === HelperTaskState::Queued) {
            $unchanged->whereNotNull('input');
        }

        $written = $unchanged->update($task->forceFill($values)->getDirty()) === 1;
        $written ? $task->syncOriginal() : $task->refresh();

        return $written;
    }

    private function leaseEnd(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds((int) config('helper.lease_seconds'));
    }

    private function maxAttempts(): int
    {
        return (int) config('helper.max_attempts');
    }
}
