<?php

namespace App\Http\Controllers;

use App\Actions\RunLinkedInSearch;
use App\Enums\LinkedInUse;
use App\Enums\PostedWithin;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The searches the person saved to find jobs on LinkedIn.
 */
class LinkedInSearchController extends Controller
{
    public function index(HelperTaskQueue $queue): Response
    {
        Gate::authorize('viewAny', LinkedInSearch::class);

        // So the page does not wait for a helper that is gone.
        $queue->releaseExpired();
        $account = LinkedInAccount::current();

        return Inertia::render('linkedin/Searches', [
            'searches' => LinkedInSearch::query()->with('task')->latest('id')->get()
                ->map(fn (LinkedInSearch $search) => [
                    ...$search->only(['id', 'keywords', 'location', 'remote', 'posted_within', 'ran_at', 'has_more']),
                    'counts' => $search->counts(),
                    'task' => $search->task?->only(['state', 'error_code']),
                ]),
            'limit' => [
                'per_day' => $account->perDay(LinkedInUse::Search),
                'used' => $account->usedToday(LinkedInUse::Search),
            ],
            'max_jobs' => (int) config('linkedin.search.max_jobs'),
            'has_helper' => Helper::query()->exists(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', LinkedInSearch::class);

        LinkedInSearch::create($request->validate([
            'keywords' => ['required', 'string', 'max:200'],
            'location' => ['nullable', 'string', 'max:100'],
            'remote' => ['required', 'boolean'],
            'posted_within' => ['nullable', Rule::enum(PostedWithin::class)],
        ], attributes: [
            'keywords' => __('linkedin_search.keywords'),
            'location' => __('linkedin_search.location'),
        ]));

        return $this->done('linkedin_search.saved');
    }

    public function run(LinkedInSearch $search, RunLinkedInSearch $searches): RedirectResponse
    {
        Gate::authorize('update', $search);
        Gate::authorize('create', HelperTask::class);
        $searches->start($search);

        return to_route('linkedin-searches.index');
    }

    public function destroy(LinkedInSearch $search, RunLinkedInSearch $searches): RedirectResponse
    {
        Gate::authorize('delete', $search);
        $searches->delete($search);

        return $this->done('linkedin_search.deleted');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return to_route('linkedin-searches.index');
    }
}
