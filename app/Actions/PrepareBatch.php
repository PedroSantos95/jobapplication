<?php

namespace App\Actions;

use App\Enums\AiProvider;
use App\Enums\BatchItemState;
use App\Enums\BatchLeftOut;
use App\Enums\DraftLanguage;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationNotReady;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\HelperTaskNotAllowed;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use App\Models\CareerProfile;
use App\Models\HelperTask;
use App\Models\JobPosting;
use App\Support\AdvertLanguage;
use App\Support\JobGroups;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Asks for several applications at once. It only groups what
 * PrepareApplication does for each job, so nothing here writes or approves
 * an application.
 */
class PrepareBatch
{
    /** How many jobs a person may choose at once. */
    public const int MAX_JOBS = 20;

    public function __construct(
        private PrepareApplication $applications,
        private HelperTaskQueue $queue,
        private JobGroups $groups,
    ) {}

    /**
     * The batch of this request, created the first time. Null when no job can
     * be prepared, and then nothing is kept.
     *
     * @param  string  $key  The same for a request that is sent again
     * @param  Collection<int, JobPosting>  $jobs
     * @param  DraftLanguage|null  $language  Without one, each job gets the language of its advert
     * @param  AiProvider|null  $ai  Without one, the default of the person
     *
     * @throws ApplicationNotReady
     */
    public function handle(string $key, Collection $jobs, ?DraftLanguage $language = null, ?AiProvider $ai = null): ?ApplicationBatch
    {
        $existing = $this->find($key);

        if ($existing !== null) {
            return $existing;
        }

        ['missing' => $missing, 'helper' => $helper] = $this->applications->readiness();

        if ($missing !== [] || $helper === 'none') {
            throw new ApplicationNotReady;
        }

        try {
            return DB::transaction(function () use ($key, $jobs, $language, $ai): ?ApplicationBatch {
                // One request at a time, so a double click asks once.
                CareerProfile::query()->lockForUpdate()->findOrFail(CareerProfile::current()->id);
                $existing = $this->find($key);

                if ($existing !== null) {
                    return $existing;
                }

                $items = $jobs->map(fn (JobPosting $job) => $this->prepare($job, $language, $ai));

                if ($items->every(fn (array $item) => $item['left_out'] !== null)) {
                    return null;
                }

                $batch = ApplicationBatch::create(['request_key' => $key]);
                $items->each(fn (array $item) => ApplicationBatchItem::create([...$item, 'application_batch_id' => $batch->id]));

                return $batch;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Created by the same request in the meantime.
            return $this->find($key) ?? throw $exception;
        }
    }

    /**
     * Cancel what has not started. Returns how many were cancelled.
     */
    public function cancelWaiting(ApplicationBatch $batch): int
    {
        // One that starts at this moment stays, because the queue checks again.
        return $this->waiting($batch)->filter(fn (HelperTask $task) => $this->queue->cancel($task))->count();
    }

    /**
     * Give what has not started to another AI, for the person.
     */
    public function changeAi(ApplicationBatch $batch, AiProvider $ai): int
    {
        return $this->waiting($batch)
            ->filter(fn (HelperTask $task) => $task->ai_provider !== $ai && $this->queue->changeAi($task, $ai))
            ->count();
    }

    /**
     * Try one job again, without touching the others. False when there is
     * nothing to try, for example because it is already going.
     *
     * @throws ApplicationNotReady
     * @throws ApplicationRefused
     * @throws HelperTaskNotAllowed
     */
    public function retry(ApplicationBatchItem $item): bool
    {
        $application = $item->application;

        if ($application === null || ! in_array($item->state(), [BatchItemState::Stopped, BatchItemState::Cancelled], true)) {
            return false;
        }

        $task = $application->helperTask;

        // A cancelled task is final, and an old one lost its data.
        return $task !== null && $this->queue->canRetry($task)
            ? $this->queue->retry($task)
            : $this->applications->again($application, $application->language, ai: $task?->ai_provider);
    }

    /**
     * @return array{application_id: int|null, job_posting_id: int, job_title: string, job_company: string, left_out: BatchLeftOut|null}
     */
    private function prepare(JobPosting $job, ?DraftLanguage $language, ?AiProvider $ai): array
    {
        $application = $this->applications->find($job);
        $leftOut = $application === null ? null : BatchLeftOut::HasApplication;

        if ($application === null) {
            // It may have closed in one place and still be open in another.
            $open = $job->isOpen() ? $job : $this->groups->of($job)->first(fn (JobPosting $same) => $same->isOpen());
            $leftOut = $open === null ? BatchLeftOut::Closed : null;
            $job = $open ?? $job;
        }

        if ($leftOut === null) {
            $application = $this->applications->handle($job, $language ?? AdvertLanguage::of($job), $ai);
        }

        return [
            'application_id' => $application?->id,
            'job_posting_id' => $job->id,
            'job_title' => $job->title,
            'job_company' => $job->company,
            'left_out' => $leftOut,
        ];
    }

    private function find(string $key): ?ApplicationBatch
    {
        return ApplicationBatch::query()->firstWhere('request_key', $key);
    }

    /**
     * @return Collection<int, HelperTask>
     */
    private function waiting(ApplicationBatch $batch): Collection
    {
        return HelperTask::query()
            ->where('state', HelperTaskState::Queued)
            ->whereIn('id', Application::query()
                ->whereIn('id', $batch->items()->whereNull('left_out')->select('application_id'))
                ->select('helper_task_id'))
            ->get();
    }
}
