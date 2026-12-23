<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Actions\RequestFitAssessments;
use App\Actions\SaveJobPosting;
use App\Enums\JobSource;
use App\Exceptions\UnreadableJobPage;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\CareerProfile;
use App\Models\JobArchive;
use App\Models\JobPosting;
use App\Support\AdvertLanguage;
use App\Support\AiChoice;
use App\Support\JobLink;
use App\Support\JobPageReader;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class JobPostingController extends Controller
{
    public function index(Request $request, PrepareApplication $applications, HelperTaskQueue $queue, AiChoice $ai): Response
    {
        Gate::authorize('viewAny', JobPosting::class);

        // So a request does not look like it is going after its helper is gone.
        $queue->releaseExpired();
        $archived = $request->boolean('archived');
        $byFit = $request->query('sort') === 'fit';
        $profileVersion = CareerProfile::current()->version();
        $jobs = JobPosting::query()
            ->select(['id', 'user_id', 'job_feed_id', 'source', 'closed_at', 'created_at', ...array_diff(JobPosting::ADVERT, ['description'])])
            ->with([
                'fit' => fn (Relation $query) => $query->select(self::columns(['score', 'recommendation', 'profile_version', 'advert_hash'])),
                'fitRequest' => fn (Relation $query) => $query->select(self::columns(['assessed_at', 'helper_task_id'])),
                'fitRequest.helperTask:id,user_id,state,error_code,ai_provider',
            ])
            ->listed()
            ->has('archive', $archived ? '>=' : '<')
            ->latest()
            ->latest('id')
            ->get();

        // Descriptions are long and there are many jobs. Only a score needs them.
        $scored = $jobs->filter(fn (JobPosting $job) => $job->fit !== null);
        $descriptions = JobPosting::query()->whereKey($scored->modelKeys())->pluck('description', 'id');
        $scored->each(fn (JobPosting $job) => $job->setAttribute('description', $descriptions[$job->id]));

        return Inertia::render('jobs/Index', [
            'archived' => $archived,
            'archivedCount' => JobPosting::query()->listed()->has('archive')->count(),
            'sort' => $byFit ? 'fit' : 'newest',
            // Those without a score come last. The sort keeps the order of equals.
            'jobs' => ($byFit ? $jobs->sortByDesc(fn (JobPosting $job) => $job->fit->score ?? -1)->values() : $jobs)
                ->map(fn (JobPosting $job) => [
                    ...$job->only(['id', 'source', 'title', 'company', 'location', 'country', 'work_mode', 'closed_at']),
                    'added_at' => $job->created_at,
                    'fit' => $job->fit === null ? null : [
                        ...$job->fit->only(['score', 'recommendation']),
                        'outdated' => $job->fit->isOutdated($profileVersion, $job),
                    ],
                    'fit_task' => self::fitTask($job),
                ]),
            'maxAssessed' => RequestFitAssessments::MAX_JOBS,
            'readiness' => $applications->readiness(),
            'ai' => $ai->forPage(),
        ]);
    }

    public function show(JobPosting $job, PrepareApplication $applications, HelperTaskQueue $queue, AiChoice $ai): Response
    {
        Gate::authorize('view', $job);
        $queue->releaseExpired();
        $applicationId = Application::query()->where('job_posting_id', $job->id)->value('id');

        return Inertia::render('jobs/Show', [
            'job' => [
                ...$job->only([
                    'id', 'source', 'url', 'title', 'company', 'location', 'country', 'work_mode', 'contract_type',
                    'salary_min', 'salary_max', 'salary_currency', 'salary_period', 'description', 'easy_apply',
                    'published_at', 'expires_at', 'closed_at', 'archived_at',
                ]),
                'added_at' => $job->created_at,
            ],
            'applicationId' => $applicationId,
            'fit' => $job->fit === null ? null : [
                ...$job->fit->only(['score', 'recommendation', 'assessed_at', 'facts']),
                ...$job->fit->rules,
                ...$job->fit->result ?? [],
                'outdated' => $job->fit->isOutdated(CareerProfile::current()->version(), $job),
            ],
            'fitTask' => self::fitTask($job, $ai),
            'readiness' => $applications->readiness(),
            'ai' => $ai->forPage(),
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

        // Only imports know these. A person cannot set them.
        $data = Arr::except($request->only(array_keys(SaveJobPosting::rules())), ['external_id', 'easy_apply']);
        $link = is_string($data['url'] ?? null) ? JobLink::parse($data['url']) : null;
        $job = $jobs->handle($this->sourceOf($link), $data);

        $job->wasRecentlyCreated
            ? $this->toast('success', __('jobs.saved'))
            : $this->toast('info', __('jobs.already_saved'));

        return to_route('jobs.show', $job);
    }

    public function archive(JobPosting $job): RedirectResponse
    {
        Gate::authorize('archive', $job);

        JobArchive::query()->createOrFirst(['job_posting_id' => $job->id], ['archived_at' => now()]);
        $this->toast('success', __('jobs.archived'));

        return to_route('jobs.show', $job);
    }

    public function restore(JobPosting $job): RedirectResponse
    {
        Gate::authorize('archive', $job);

        JobArchive::query()->where('job_posting_id', $job->id)->delete();
        $this->toast('success', __('jobs.restored'));

        return to_route('jobs.show', $job);
    }

    /**
     * The newest request about the fit, while it has no answer. A page that
     * offers the other AI also says how the AIs are.
     *
     * @return array<string, mixed>|null
     */
    private static function fitTask(JobPosting $job, ?AiChoice $ai = null): ?array
    {
        $request = $job->fitRequest;
        $task = $request?->assessed_at === null ? $request?->helperTask : null;

        return $task === null ? null : [
            ...$task->only(['id', 'state', 'error_code', 'ai_provider']),
            ...$ai?->forTask($task) ?? [],
        ];
    }

    /**
     * Only what a list needs, with the table, because the newest one is found
     * with a join.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private static function columns(array $columns): array
    {
        return array_map(fn (string $column) => "fit_assessments.{$column}", ['id', 'user_id', 'job_posting_id', ...$columns]);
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
