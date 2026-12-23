<?php

namespace App\Http\Controllers;

use App\Actions\FollowCompany;
use App\Enums\JobFeedProblem;
use App\Models\FollowedCompany;
use App\Support\CompanyLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The companies the person follows at Greenhouse, Lever and Ashby.
 */
class CompanyController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', FollowedCompany::class);

        return Inertia::render('jobs/Companies', [
            'companies' => FollowedCompany::query()->with('feed')->get()
                ->map(fn (FollowedCompany $company) => [
                    'id' => $company->id,
                    ...$company->feed->only(['name', 'source', 'finished_at', 'problem']),
                    'url' => $company->feed->address(),
                    'open_jobs' => $company->feed->jobs()->whereNull('closed_at')->count(),
                    'importing' => $company->feed->isRunning() || $company->feed->isDue(),
                ])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values(),
        ]);
    }

    /**
     * Say which company an address is of. Nothing is saved.
     */
    public function look(Request $request, FollowCompany $companies): JsonResponse
    {
        Gate::authorize('create', FollowedCompany::class);
        $link = $this->link($request);
        // A large company is slow to read.
        set_time_limit(120);
        $company = $companies->look($link);

        return response()->json($company instanceof JobFeedProblem
            ? ['status' => 'failed', 'message' => __("companies.problem.{$company->value}")]
            : ['status' => 'found', 'company' => [...$company, 'source' => $link->source]]);
    }

    public function store(Request $request, FollowCompany $companies): RedirectResponse
    {
        Gate::authorize('create', FollowedCompany::class);
        $link = $this->link($request);

        if (FollowedCompany::query()->count() >= FollowCompany::MAX) {
            throw ValidationException::withMessages(['url' => __('companies.too_many', ['max' => FollowCompany::MAX])]);
        }

        set_time_limit(120);
        $company = $companies->handle($link);

        if ($company instanceof JobFeedProblem) {
            throw ValidationException::withMessages(['url' => __("companies.problem.{$company->value}")]);
        }

        return $company->wasRecentlyCreated
            ? $this->done('success', 'companies.followed', $company)
            : $this->done('info', 'companies.already_followed', $company);
    }

    public function destroy(FollowedCompany $company): RedirectResponse
    {
        Gate::authorize('delete', $company);
        $company->delete();

        return $this->done('success', 'companies.unfollowed', $company);
    }

    private function link(Request $request): CompanyLink
    {
        $request->validate(['url' => ['required', 'string', 'max:2048']], attributes: ['url' => __('companies.url')]);

        return CompanyLink::parse($request->string('url')->value())
            ?? throw ValidationException::withMessages(['url' => __('companies.unknown_link')]);
    }

    private function done(string $type, string $message, FollowedCompany $company): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => __($message, ['company' => $company->feed->name])]);

        return to_route('companies.index');
    }
}
