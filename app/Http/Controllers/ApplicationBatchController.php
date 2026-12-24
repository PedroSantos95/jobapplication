<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Actions\PrepareBatch;
use App\Actions\ReviewBatch;
use App\Actions\TrackApplication;
use App\Enums\AiProvider;
use App\Enums\ApplicationState;
use App\Enums\BatchItemState;
use App\Enums\DraftLanguage;
use App\Exceptions\ApplicationNotReady;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\HelperTaskNotAllowed;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use App\Models\JobPosting;
use App\Support\AiChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Several applications asked for together, and going through them one by one.
 * Approving and editing are in ApplicationController, for one at a time.
 */
class ApplicationBatchController extends Controller
{
    public function __construct(private PrepareBatch $batches, private ReviewBatch $review) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApplicationBatch::class);
        $data = $request->validate(
            [
                'key' => ['required', 'uuid'],
                'jobs' => ['required', 'list', 'max:'.PrepareBatch::MAX_JOBS],
                'jobs.*' => ['integer', 'distinct'],
                'language' => ['nullable', Rule::enum(DraftLanguage::class)],
                'ai' => ['nullable', Rule::enum(AiProvider::class)],
            ],
            ['jobs.max' => __('jobs.fit.too_many', ['max' => PrepareBatch::MAX_JOBS])],
            ['language' => __('applications.field.language'), 'ai' => __('ai.field')],
        );
        $jobs = JobPosting::query()->whereKey($data['jobs'])->get();
        abort_if($jobs->count() !== count($data['jobs']), 404);

        try {
            $batch = $this->batches->handle(
                strtolower($data['key']),
                // The order of the list, which is the order they are written in.
                $jobs->sortBy(fn (JobPosting $job) => array_search($job->id, array_map(intval(...), $data['jobs']), true))->values(),
                $request->enum('language', DraftLanguage::class),
                $request->enum('ai', AiProvider::class),
            );
        } catch (ApplicationNotReady) {
            return $this->say('error', __('applications.not_ready'), back());
        }

        return $batch === null
            ? $this->say('info', __('batches.nothing_to_prepare'), back())
            : to_route('batches.show', $batch);
    }

    public function show(ApplicationBatch $batch, HelperTaskQueue $queue, AiChoice $ai, PrepareApplication $applications): Response
    {
        Gate::authorize('view', $batch);

        // So a request does not look like it is going after its helper is gone.
        $queue->releaseExpired();
        $items = $batch->items()->with(['application:id,user_id,state,helper_task_id', 'application.helperTask'])->get()
            ->map(function (ApplicationBatchItem $item) use ($ai): array {
                $state = $item->state();
                $task = in_array($state, [BatchItemState::Waiting, BatchItemState::Stopped], true) ? $item->application?->helperTask : null;

                return [
                    ...$item->only(['id', 'application_id', 'job_posting_id', 'job_title', 'job_company', 'left_out']),
                    'state' => $state,
                    'later' => $item->later_at !== null,
                    'task' => $task === null ? null : [...$task->only(['id', 'state', 'error_code']), ...$ai->forTask($task)],
                ];
            });

        return Inertia::render('applications/Batch', [
            'batch' => $batch->only(['id', 'created_at']),
            'items' => $items,
            'helper' => $applications->readiness()['helper'],
        ]);
    }

    /**
     * Start going through what is finished, or go on.
     */
    public function review(ApplicationBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        return $this->open($batch, $this->review->start($batch));
    }

    public function later(Request $request, ApplicationBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        return $this->open($batch, $this->review->later($batch, $this->applicationOf($request, $batch)));
    }

    /**
     * The person does not want to apply. It is recorded as giving up, and can
     * be undone in the history of the application.
     */
    public function discard(Request $request, ApplicationBatch $batch, TrackApplication $tracking): RedirectResponse
    {
        Gate::authorize('update', $batch);
        $application = $this->applicationOf($request, $batch);
        Gate::authorize('update', $application);
        $request->validate(['seen' => ['required', 'integer']]);

        try {
            $tracking->change($application, ApplicationState::Withdrawn, $request->integer('seen'));
        } catch (ApplicationRefused $refused) {
            return $this->say('error', __("applications.refused.{$refused->reason}"), $this->open($batch, $application));
        }

        return $this->say('success', __('batches.discarded', ['title' => $application->job_title]), $this->open($batch, $this->review->next($batch)));
    }

    public function cancel(ApplicationBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);
        $cancelled = $this->batches->cancelWaiting($batch);

        return $this->say(
            $cancelled === 0 ? 'info' : 'success',
            match ($cancelled) {
                0 => __('batches.nothing_to_cancel'),
                1 => __('batches.cancelled_one'),
                default => __('batches.cancelled', ['count' => $cancelled]),
            },
            to_route('batches.show', $batch),
        );
    }

    public function retry(ApplicationBatch $batch, int $item): RedirectResponse
    {
        Gate::authorize('update', $batch);
        $item = $batch->items()->findOrFail($item);
        $back = to_route('batches.show', $batch);

        try {
            return $this->batches->retry($item)
                ? $this->say('success', __('helper_tasks.retried'), $back)
                : $this->say('info', __('helper_tasks.changed'), $back);
        } catch (ApplicationNotReady) {
            return $this->say('error', __('applications.not_ready'), $back);
        } catch (ApplicationRefused $refused) {
            return $this->say('error', __("applications.refused.{$refused->reason}"), $back);
        } catch (HelperTaskNotAllowed) {
            return $this->say('error', __('helper_tasks.error.not_allowed'), $back);
        }
    }

    /**
     * Give what has not started to another AI, because the person asked.
     */
    public function changeAi(Request $request, ApplicationBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);
        $data = $request->validate(['ai' => ['required', Rule::enum(AiProvider::class)]], attributes: ['ai' => __('ai.field')]);
        $ai = AiProvider::from($data['ai']);
        $back = to_route('batches.show', $batch);

        return $this->batches->changeAi($batch, $ai) === 0
            ? $this->say('info', __('helper_tasks.changed'), $back)
            : $this->say('success', __('batches.ai_changed', ['ai' => $ai->label()]), $back);
    }

    private function applicationOf(Request $request, ApplicationBatch $batch): Application
    {
        $request->validate(['application' => ['required', 'integer']]);

        return Application::query()
            ->whereIn('id', $batch->items()->whereNull('left_out')->select('application_id'))
            ->findOrFail($request->integer('application'));
    }

    private function open(ApplicationBatch $batch, ?Application $application): RedirectResponse
    {
        return $application === null
            ? to_route('batches.show', $batch)
            : to_route('applications.show', [$application, 'batch' => $batch->id]);
    }

    private function say(string $type, string $message, RedirectResponse $response): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return $response;
    }
}
