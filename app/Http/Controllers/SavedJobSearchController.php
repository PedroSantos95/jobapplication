<?php

namespace App\Http\Controllers;

use App\Models\JobPosting;
use App\Models\SavedJobSearch;
use App\Support\JobFilters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The filters of the job list that a person kept.
 */
class SavedJobSearchController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', SavedJobSearch::class);

        $filters = JobFilters::from($request->array('filters'))->toQuery();
        $data = $request->validate(
            ['name' => ['required', 'string', 'max:100', Rule::unique(SavedJobSearch::class)->where('user_id', $request->user()?->id)]],
            ['name.unique' => __('jobs.search.name_taken')],
            ['name' => __('jobs.search.name')],
        );

        if ($filters === [] || SavedJobSearch::query()->count() >= SavedJobSearch::MAX) {
            throw ValidationException::withMessages([
                'name' => $filters === [] ? __('jobs.search.no_filters') : __('jobs.search.too_many', ['max' => SavedJobSearch::MAX]),
            ]);
        }

        SavedJobSearch::create([...$data, 'filters' => $filters, 'last_seen_job_id' => $this->newestJob()]);
        $this->toast('jobs.search.saved');

        return to_route('jobs.index', $filters);
    }

    /**
     * Go to its list. From now on, only what comes later is new.
     */
    public function open(SavedJobSearch $search): RedirectResponse
    {
        Gate::authorize('update', $search);
        $search->update(['last_seen_job_id' => $this->newestJob()]);

        return to_route('jobs.index', $search->jobFilters()->toQuery());
    }

    public function destroy(SavedJobSearch $search): RedirectResponse
    {
        Gate::authorize('delete', $search);
        $search->delete();
        $this->toast('jobs.search.deleted');

        return back();
    }

    private function newestJob(): int
    {
        return (int) JobPosting::query()->max('id');
    }

    private function toast(string $message): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);
    }
}
