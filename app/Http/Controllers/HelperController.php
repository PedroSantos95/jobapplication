<?php

namespace App\Http\Controllers;

use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperLinkCode;
use App\Models\HelperTask;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The computers linked to the person's account.
 */
class HelperController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', Helper::class);

        return Inertia::render('helper/Index', [
            'helpers' => Helper::query()
                ->latest('id')
                ->get()
                ->map(fn (Helper $helper) => $helper->only(['id', 'name', 'version', 'last_seen_at'])),
        ]);
    }

    public function storeCode(): RedirectResponse
    {
        Gate::authorize('create', HelperLinkCode::class);

        [$record, $code] = HelperLinkCode::issue();

        // Flashed, so the code does not stay in the page or its history.
        Inertia::flash('helperLinkCode', ['code' => $code, 'expires_at' => $record->expires_at->toJSON()]);

        return to_route('helpers.index');
    }

    public function check(HelperTaskQueue $queue): RedirectResponse
    {
        Gate::authorize('create', HelperTask::class);

        $waiting = HelperTask::query()
            ->where('type', 'ai_check')
            ->whereIn('state', [HelperTaskState::Queued, HelperTaskState::Running])
            ->exists();

        if (! $waiting) {
            $queue->add('ai_check', ['prompt' => __('helpers.check_prompt')]);
        }

        return to_route('helper-tasks.index');
    }

    public function destroy(Helper $helper, HelperTaskQueue $queue): RedirectResponse
    {
        Gate::authorize('delete', $helper);

        DB::transaction(function () use ($helper, $queue): void {
            $queue->releaseHeldBy($helper);
            $helper->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('helpers.removed')]);

        return to_route('helpers.index');
    }
}
