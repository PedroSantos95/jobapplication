<?php

namespace App\Http\Controllers;

use App\Enums\HelperTaskState;
use App\Enums\LinkedInUse;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The person's own LinkedIn settings: the connection, the pause and the daily
 * limits.
 */
class LinkedInController extends Controller
{
    private const array OWN_TASKS = ['linkedin_connect', 'linkedin_disconnect'];

    public function show(HelperTaskQueue $queue): Response
    {
        $account = LinkedInAccount::current();
        Gate::authorize('view', $account);

        // So the page does not wait for a helper that is gone.
        $queue->releaseExpired();

        return Inertia::render('linkedin/Show', [
            'connected' => $account->isConnected(),
            'checked_at' => $account->checked_at,
            'paused' => $account->isPaused() ? ['at' => $account->paused_at, 'reason' => $account->pause_reason] : null,
            'limits' => array_map(fn (LinkedInUse $use) => [
                'use' => $use,
                'per_day' => $account->perDay($use),
                'max' => $use->maxPerDay(),
                'used' => $account->usedToday($use),
            ], LinkedInUse::cases()),
            'send_without_review' => $account->send_without_review,
            'has_helper' => Helper::query()->exists(),
            'task' => HelperTask::query()
                ->whereIn('type', self::OWN_TASKS)
                ->latest('id')
                ->first()
                ?->only(['type', 'state', 'error_code']),
        ]);
    }

    public function connect(HelperTaskQueue $queue): RedirectResponse
    {
        return $this->queueOnce($queue, 'linkedin_connect');
    }

    public function disconnect(HelperTaskQueue $queue): RedirectResponse
    {
        return $this->queueOnce($queue, 'linkedin_disconnect');
    }

    public function resume(): RedirectResponse
    {
        $account = LinkedInAccount::current();
        Gate::authorize('update', $account);
        $account->resume();

        return $this->done('linkedin.resumed');
    }

    public function updateLimits(Request $request): RedirectResponse
    {
        $account = LinkedInAccount::current();
        Gate::authorize('update', $account);

        $data = $request->validate([
            'search' => ['required', 'integer', 'min:0', 'max:'.LinkedInUse::Search->maxPerDay()],
            'application' => ['required', 'integer', 'min:0', 'max:'.LinkedInUse::Application->maxPerDay()],
        ]);

        $account->forceFill([
            'searches_per_day' => (int) $data['search'],
            'applications_per_day' => (int) $data['application'],
        ])->save();

        return $this->done('linkedin.limits_saved');
    }

    public function updateReview(Request $request): RedirectResponse
    {
        $account = LinkedInAccount::current();
        Gate::authorize('update', $account);
        $data = $request->validate(['send_without_review' => ['required', 'boolean']]);
        $account->forceFill($data)->save();

        return $this->done('linkedin.review_saved');
    }

    private function queueOnce(HelperTaskQueue $queue, string $type): RedirectResponse
    {
        Gate::authorize('create', HelperTask::class);

        $waiting = HelperTask::query()
            ->where('type', $type)
            ->whereIn('state', [HelperTaskState::Queued, HelperTaskState::Running])
            ->exists();

        if (! $waiting) {
            $queue->add($type, []);
        }

        return to_route('linkedin.show');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return to_route('linkedin.show');
    }
}
