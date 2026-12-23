<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Actions\SaveJobPosting;
use App\Enums\JobSource;
use App\Exceptions\UnreadableJobPage;
use App\Models\Application;
use App\Models\JobPosting;
use App\Support\AdvertLanguage;
use App\Support\JobLink;
use App\Support\JobPageReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class JobPostingController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', JobPosting::class);

        $archived = $request->boolean('archived');

        return Inertia::render('jobs/Index', [
            'archived' => $archived,
            'archivedCount' => JobPosting::query()->whereNotNull('archived_at')->count(),
            'jobs' => JobPosting::query()
                ->select(['id', 'user_id', 'title', 'company', 'location', 'country', 'work_mode', 'created_at'])
                ->whereNull('archived_at', not: $archived)
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (JobPosting $job) => [
                    ...$job->only(['id', 'title', 'company', 'location', 'country', 'work_mode']),
                    'added_at' => $job->created_at,
                ]),
        ]);
    }

    public function show(JobPosting $job, PrepareApplication $applications): Response
    {
        Gate::authorize('view', $job);
        $applicationId = Application::query()->where('job_posting_id', $job->id)->value('id');

        return Inertia::render('jobs/Show', [
            'job' => [
                ...$job->only([
                    'id', 'source', 'url', 'title', 'company', 'location', 'country', 'work_mode', 'contract_type',
                    'salary_min', 'salary_max', 'salary_currency', 'salary_period', 'description', 'published_at',
                    'expires_at', 'archived_at',
                ]),
                'added_at' => $job->created_at,
            ],
            'applicationId' => $applicationId,
            // Only for starting an application.
            'readiness' => $applicationId === null ? $applications->readiness() : null,
            'advertLanguage' => AdvertLanguage::of($job),
        ]);
    }

    /**
     * Read the page of a link to fill in the form. Nothing is saved.
     */
    public function readLink(Request $request, SaveJobPosting $jobs, JobPageReader $reader): JsonResponse
    {
        Gate::authorize('create', JobPosting::class);

        $request->validate(
            ['url' => ['required', ...SaveJobPosting::rules()['url']]],
            attributes: ['url' => __('jobs.field.url')],
        );
        $link = JobLink::parse($request->string('url')->value()) ?? abort(422);
        $existing = $jobs->find($this->sourceOf($link), $link->linkedInJobId(), $link);

        if ($existing !== null) {
            $this->toast('info', __('jobs.already_saved'));

            return response()->json(['status' => 'existing', 'id' => $existing->id]);
        }

        try {
            return response()->json(['status' => 'read', 'job' => $reader->read($link)]);
        } catch (UnreadableJobPage $exception) {
            return response()->json(['status' => 'failed', 'message' => $exception->getMessage()]);
        }
    }

    public function store(Request $request, SaveJobPosting $jobs): RedirectResponse
    {
        Gate::authorize('create', JobPosting::class);

        // The external ID says which import a job belongs to. A person cannot set it.
        $data = Arr::except($request->only(array_keys(SaveJobPosting::rules())), 'external_id');
        $link = is_string($data['url'] ?? null) ? JobLink::parse($data['url']) : null;
        $job = $jobs->handle($this->sourceOf($link), $data);

        $job->wasRecentlyCreated
            ? $this->toast('success', __('jobs.saved'))
            : $this->toast('info', __('jobs.already_saved'));

        return to_route('jobs.show', $job);
    }

    public function archive(JobPosting $job): RedirectResponse
    {
        Gate::authorize('update', $job);

        $job->update(['archived_at' => $job->archived_at ?? now()]);
        $this->toast('success', __('jobs.archived'));

        return to_route('jobs.show', $job);
    }

    public function restore(JobPosting $job): RedirectResponse
    {
        Gate::authorize('update', $job);

        $job->update(['archived_at' => null]);
        $this->toast('success', __('jobs.restored'));

        return to_route('jobs.show', $job);
    }

    private function sourceOf(?JobLink $link): JobSource
    {
        return match (true) {
            $link === null => JobSource::Text,
            $link->isLinkedIn() => JobSource::LinkedIn,
            default => JobSource::Link,
        };
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
