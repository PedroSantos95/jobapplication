<?php

namespace App\Support;

use App\Enums\AiProvider;
use App\Enums\AiStatus;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperTask;
use Illuminate\Support\Collection;

/**
 * Which AI does the work of the current person. Only the person changes it:
 * when one is not ready its tasks wait, and the pages offer the other.
 */
class AiChoice
{
    /** @var Collection<int, Helper>|null Read once for a page. */
    private ?Collection $helpers = null;

    public function __construct(private CurrentUser $currentUser, private HelperTaskQueue $queue) {}

    /**
     * What a page needs to let the person choose. An AI no computer spoke of
     * has no status.
     *
     * @return array{default: AiProvider, statuses: array<string, AiStatus|null>}
     */
    public function forPage(): array
    {
        $working = $this->working();

        return [
            'default' => $this->currentUser->ai(),
            'statuses' => $this->statuses($working->isEmpty() ? $this->helpers() : $working),
        ];
    }

    /**
     * Which AI a task uses, whether it waits for that AI, and the one the
     * person could use instead.
     *
     * @return array{ai_provider: AiProvider|null, ai_model: string|null, waits_for_ai: bool, other_ai: AiProvider|null}
     */
    public function forTask(HelperTask $task): array
    {
        $statuses = $this->statuses($this->working());
        $chosen = $task->ai_provider;
        $waits = $chosen !== null
            && $task->state === HelperTaskState::Queued
            && ! in_array($statuses[$chosen->value], [AiStatus::Ready, null], true);
        $offers = $chosen !== null && ($waits || $this->queue->canRetry($task));

        return [
            'ai_provider' => $chosen,
            'ai_model' => $task->ai_model,
            'waits_for_ai' => $waits,
            'other_ai' => ! $offers ? null : array_find(
                AiProvider::cases(),
                fn (AiProvider $ai) => $ai !== $chosen && $statuses[$ai->value] === AiStatus::Ready,
            ),
        ];
    }

    /**
     * The best status of each AI on any of these computers.
     *
     * @param  Collection<int, Helper>  $helpers
     * @return array<string, AiStatus|null>
     */
    private function statuses(Collection $helpers): array
    {
        $statuses = [];

        foreach (AiProvider::cases() as $ai) {
            $known = $helpers->map(fn (Helper $helper) => $helper->ai_status[$ai->value] ?? null)->all();
            $statuses[$ai->value] = array_find(AiStatus::cases(), fn (AiStatus $status) => in_array($status->value, $known, true));
        }

        return $statuses;
    }

    /**
     * @return Collection<int, Helper>
     */
    private function working(): Collection
    {
        return $this->helpers()->filter(fn (Helper $helper) => $helper->isWorking());
    }

    /**
     * @return Collection<int, Helper>
     */
    private function helpers(): Collection
    {
        return $this->helpers ??= Helper::query()->get()->toBase();
    }
}
