<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Enums\DraftLanguage;
use App\Exceptions\ApplicationNotReady;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\JobPosting;
use App\Support\DraftChecks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ApplicationController extends Controller
{
    public function __construct(private PrepareApplication $applications) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Application::class);

        return Inertia::render('applications/Index', [
            'applications' => Application::query()
                ->select(['id', 'user_id', 'job_title', 'job_company', 'state', 'created_at'])
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (Application $application) => $application->only(['id', 'job_title', 'job_company', 'state', 'created_at'])),
        ]);
    }

    public function show(Request $request, Application $application, HelperTaskQueue $queue): Response
    {
        Gate::authorize('view', $application);

        // So the request does not look like it is going after its helper is gone.
        $queue->releaseExpired();

        $drafts = $application->drafts()->select(['id', 'application_id', 'user_id', 'version', 'language', 'created_at'])->get();
        $wanted = $request->query('version');
        $shown = $wanted === null ? $drafts->first() : $drafts->firstWhere('version', (int) $wanted) ?? abort(404);
        $draft = $shown === null ? null : ApplicationDraft::query()->findOrFail($shown->id);
        $draft?->setRelation('application', $application);

        return Inertia::render('applications/Show', [
            'application' => $application->only([
                'id', 'job_posting_id', 'state', 'language', 'job_title', 'job_company', 'job_url', 'created_at',
            ]),
            'task' => $application->helperTask?->only(['state', 'error_code']),
            'versions' => $drafts->map(fn (ApplicationDraft $draft) => $draft->only(['version', 'language', 'created_at'])),
            'draft' => $draft === null ? null : [
                'version' => $draft->version,
                'content' => $draft->content,
                'checks' => DraftChecks::of($draft),
            ],
            'readiness' => $this->applications->readiness(),
        ]);
    }

    public function store(Request $request, JobPosting $job): RedirectResponse
    {
        Gate::authorize('view', $job);
        Gate::authorize('create', Application::class);
        $language = $this->language($request);

        try {
            return to_route('applications.show', $this->applications->handle($job, $language));
        } catch (ApplicationNotReady) {
            $this->toast('error', __('applications.not_ready'));

            return to_route('jobs.show', $job);
        }
    }

    public function again(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $language = $this->language($request);

        try {
            if (! $this->applications->again($application, $language)) {
                $this->toast('info', __('applications.already_asked'));
            }
        } catch (ApplicationNotReady) {
            $this->toast('error', __('applications.not_ready'));
        }

        // Without the version in the address, so the new one shows up.
        return to_route('applications.show', $application);
    }

    private function language(Request $request): DraftLanguage
    {
        $data = $request->validate(
            ['language' => ['required', Rule::enum(DraftLanguage::class)]],
            attributes: ['language' => __('applications.field.language')],
        );

        return DraftLanguage::from($data['language']);
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
