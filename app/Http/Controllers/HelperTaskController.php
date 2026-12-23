<?php

namespace App\Http\Controllers;

use App\Exceptions\HelperTaskNotAllowed;
use App\HelperTasks\HelperTaskQueue;
use App\Models\HelperTask;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The person's view of what the helper is doing.
 */
class HelperTaskController extends Controller
{
    private const int SHOWN = 50;

    public function __construct(private HelperTaskQueue $queue) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', HelperTask::class);

        // So a task does not look like it is running after its helper is gone.
        $this->queue->releaseExpired();

        return Inertia::render('helper/Tasks', [
            'tasks' => HelperTask::query()
                ->latest('id')
                ->limit(self::SHOWN)
                ->get()
                ->map(fn (HelperTask $task) => [
                    ...$task->only(['id', 'type', 'state', 'error_code', 'attempts', 'max_attempts', 'created_at', 'finished_at']),
                    'may_have_submitted' => $task->mayHaveSubmitted(),
                    'can_retry' => $this->queue->canRetry($task),
                    'can_cancel' => $task->canCancel(),
                ]),
        ]);
    }

    public function retry(Request $request, HelperTask $task): RedirectResponse
    {
        Gate::authorize('update', $task);

        // The page asks first. This covers a page that was open for long.
        if ($task->mayHaveSubmitted() && ! $request->boolean('confirmed')) {
            return $this->done('error', __('helper_tasks.check_first'));
        }

        try {
            return $this->queue->retry($task)
                ? $this->done('success', __('helper_tasks.retried'))
                : $this->done('info', __('helper_tasks.changed'));
        } catch (HelperTaskNotAllowed) {
            return $this->done('error', __('helper_tasks.error.not_allowed'));
        }
    }

    public function cancel(HelperTask $task): RedirectResponse
    {
        Gate::authorize('update', $task);

        return $this->queue->cancel($task)
            ? $this->done('success', __('helper_tasks.cancelled'))
            : $this->done('info', __('helper_tasks.changed'));
    }

    private function done(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('helper-tasks.index');
    }
}
