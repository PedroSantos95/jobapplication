<?php

namespace App\Http\Controllers;

use App\Enums\AiProvider;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperLinkCode;
use App\Models\HelperTask;
use App\Support\AiChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The computers linked to the person's account.
 */
class HelperController extends Controller
{
    public function index(AiChoice $ai): Response
    {
        Gate::authorize('viewAny', Helper::class);

        return Inertia::render('helper/Index', [
            'helpers' => Helper::query()
                ->latest('id')
                ->get()
                ->map(fn (Helper $helper) => [
                    ...$helper->only(['id', 'name', 'version', 'last_seen_at', 'ai_status']),
                    'state' => $helper->state(),
                    'newer_version' => $helper->newerVersion(),
                ]),
            'download_url' => config('helper.download_url') ?: null,
            'ai' => $ai->forPage(),
        ]);
    }

    /**
     * The AI for new requests. The tasks there are keep theirs.
     */
    public function updateAi(Request $request): RedirectResponse
    {
        $data = $request->validate(['ai' => ['required', Rule::enum(AiProvider::class)]], attributes: ['ai' => __('ai.field')]);
        $ai = AiProvider::from($data['ai']);
        $request->user()->forceFill(['ai_provider' => $ai])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('ai.default_saved', ['ai' => $ai->label()])]);

        return to_route('helpers.index');
    }

    /**
     * Try an AI again before its limit was due to reset. Several pages offer
     * this, and the person stays on the one they were.
     */
    public function resumeAi(Request $request, HelperTaskQueue $queue): RedirectResponse
    {
        $data = $request->validate(['ai' => ['required', Rule::enum(AiProvider::class)]], attributes: ['ai' => __('ai.field')]);
        $ai = AiProvider::from($data['ai']);
        $queue->resumeAi($ai);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('ai.resumed', ['ai' => $ai->label()])]);

        return back(fallback: route('helper-tasks.index'));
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
