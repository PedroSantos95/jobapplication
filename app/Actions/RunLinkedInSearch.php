<?php

namespace App\Actions;

use App\Enums\ImportOutcome;
use App\Enums\JobSource;
use App\HelperTasks\HelperTaskQueue;
use App\HelperTasks\SearchLinkedInJobs;
use App\Models\HelperTask;
use App\Models\LinkedInSearch;
use App\Support\JobPageReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Runs a saved LinkedIn search through the helper, and keeps the jobs it
 * finds. Only the last run of each search is remembered.
 */
class RunLinkedInSearch
{
    public function __construct(
        private HelperTaskQueue $queue,
        private SaveJobPosting $jobs,
        private JobPageReader $reader,
    ) {}

    /**
     * Ask the helper to run it. Nothing happens while it already runs.
     */
    public function start(LinkedInSearch $search): void
    {
        DB::transaction(function () use ($search): void {
            $search = LinkedInSearch::query()->lockForUpdate()->findOrFail($search->id);

            if ($search->task?->state->isActive()) {
                return;
            }

            // One that waits for the person is replaced by this one.
            $this->cancel($search);

            $task = $this->queue->add(SearchLinkedInJobs::NAME, [
                'keywords' => $search->keywords,
                'location' => $search->location,
                'remote' => $search->remote,
                'posted_within' => $search->posted_within?->value,
                'max_pages' => (int) config('linkedin.search.max_pages'),
                'max_jobs' => (int) config('linkedin.search.max_jobs'),
            ]);

            $search->forceFill([
                'helper_task_id' => $task->id,
                'outcomes' => [],
                'has_more' => false,
                'ran_at' => now(),
            ])->save();
        });
    }

    /** The jobs it found stay. */
    public function delete(LinkedInSearch $search): void
    {
        DB::transaction(function () use ($search): void {
            $this->cancel($search);
            $search->delete();
        });
    }

    /**
     * Keep one job of a run. Without what a job needs, it is only counted.
     *
     * @param  array<string, mixed>  $part  Fits `linkedin_search/v1/part.json`
     */
    public function saveJob(HelperTask $task, array $part): void
    {
        $outcome = $part['job'] === null ? ImportOutcome::Skipped : $this->import($part);
        $search = $this->searchOf($task);

        if ($search === null) {
            return;
        }

        $before = $search->outcomes[$part['id']] ?? ImportOutcome::Skipped->value;

        // A run that starts over finds its own new jobs again.
        if ($before === ImportOutcome::Skipped->value) {
            $search->forceFill(['outcomes' => array_replace($search->outcomes, [$part['id'] => $outcome->value])])->save();
        }
    }

    public function finish(HelperTask $task, bool $hasMore): void
    {
        $this->searchOf($task)?->forceFill(['has_more' => $hasMore])->save();
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function import(array $part): ImportOutcome
    {
        try {
            $job = $this->jobs->import(JobSource::LinkedIn, [
                ...$this->reader->fields($part['job']),
                'external_id' => $part['id'],
                'url' => "https://www.linkedin.com/jobs/view/{$part['id']}",
                'easy_apply' => $part['easy_apply'],
            ]);
        } catch (ValidationException) {
            return ImportOutcome::Skipped;
        }

        return $job->wasRecentlyCreated ? ImportOutcome::Created : ImportOutcome::Updated;
    }

    /** Null when the search was deleted, or has run again since. */
    private function searchOf(HelperTask $task): ?LinkedInSearch
    {
        return LinkedInSearch::query()->where('helper_task_id', $task->id)->first();
    }

    private function cancel(LinkedInSearch $search): void
    {
        if ($search->task?->canCancel()) {
            $this->queue->cancel($search->task);
        }
    }
}
