<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Actions\PrepareBatch;
use App\Actions\RequestFitAssessments;
use App\Actions\SaveJobPosting;
use App\Enums\JobSource;
use App\Exceptions\UnreadableJobPage;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\CareerProfile;
use App\Models\JobArchive;
use App\Models\JobPosting;
use App\Models\JobSeparation;
use App\Models\SavedJobSearch;
use App\Support\AdvertLanguage;
use App\Support\AiChoice;
use App\Support\JobFilters;
use App\Support\JobGroups;
use App\Support\JobLink;
use App\Support\JobList;
use App\Support\JobPageReader;
use Illuminate\Database\Eloquent\Collection;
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
    public function __construct(private JobGroups $groups) {}

    public function index(Request $request, PrepareApplication $applications, HelperTaskQueue $queue, AiChoice $ai, JobList $list): Response
    {
        Gate::authorize('viewAny', JobPosting::class);

        // So a request does not look like it is going after its helper is gone.
        $queue->releaseExpired();
        $archived = $request->boolean('archived');
        $byFit = $request->query('sort') === 'fit';
        $filters = JobFilters::from($request->query());
        $page = null;
        $found = function () use (&$page, $list, $filters, $archived, $byFit, $request): array {
            return $page ??= $list->page($filters, $archived, $byFit, $request->integer('page', 1));
        };

        return Inertia::render('jobs/Index', [
            'archived' => $archived,
            'archivedCount' => fn () => $list->countArchived(),
            'sort' => $byFit ? 'fit' : 'newest',
            // As an object also when empty.
            'filters' => (object) $filters->toQuery(),
            'jobs' => fn () => $this->listed($found()['groups']),
            'pagination' => fn () => Arr::except($found(), 'groups'),
            'hasJobs' => fn () => $this->groups->visible()->exists(),
            'sources' => fn () => $this->groups->visible()->distinct()->orderBy('source')->pluck('source'),
            'searches' => fn () => SavedJobSearch::query()->orderBy('name')->get()->map(fn (SavedJobSearch $search) => [
                ...$search->only(['id', 'name']),
                'filters' => (object) $search->jobFilters()->toQuery(),
            ]),
            // Each one is a search, so the page does not wait for them.
            'newJobs' => Inertia::defer(fn () => (object) SavedJobSearch::query()->get()
                ->mapWithKeys(fn (SavedJobSearch $search) => [$search->id => $list->countNew($search)])->all()),
            // The same for asking about the fit and for preparing several.
            'maxSelected' => min(RequestFitAssessments::MAX_JOBS, PrepareBatch::MAX_JOBS),
            'readiness' => fn () => $applications->readiness(),
            'ai' => fn () => $ai->forPage(),
        ]);
    }

    public function show(JobPosting $job, PrepareApplication $applications, HelperTaskQueue $queue, AiChoice $ai): Response
    {
        Gate::authorize('view', $job);
        $queue->releaseExpired();
        $group = $this->groups->of($job);
        $fitted = self::newest($group, 'fit');

        return Inertia::render('jobs/Show', [
            'job' => [
                ...$job->only([
                    'id', 'source', 'url', 'title', 'company', 'location', 'country', 'work_mode', 'contract_type',
                    'salary_min', 'salary_max', 'salary_currency', 'salary_period', 'description', 'easy_apply',
                    'published_at', 'expires_at', 'closed_at',
                ]),
                'archived_at' => $group->map(fn (JobPosting $member) => $member->archived_at)->filter()->min(),
                'added_at' => $job->created_at,
                'expired' => $job->isExpired(),
                'old' => $job->isOld(),
                'separated' => $this->groups->isSeparated($job),
                'same' => $group->except([$job->id])->values()->map(fn (JobPosting $member) => [
                    ...$member->only(['id', 'source', 'url', 'title', 'company', 'closed_at']),
                    'added_at' => $member->created_at,
                ]),
            ],
            'applicationId' => $applications->find($job)?->id,
            'fit' => $fitted?->fit === null ? null : [
                ...$fitted->fit->only(['score', 'recommendation', 'assessed_at', 'facts']),
                ...$fitted->fit->rules,
                ...$fitted->fit->result ?? [],
                'outdated' => $fitted->fit->isOutdated(CareerProfile::current()->version(), $fitted),
            ],
            'fitTask' => self::fitTask(self::newest($group, 'fitRequest'), $ai),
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

        JobArchive::query()->whereIn('job_posting_id', $this->groups->of($job)->modelKeys())->delete();
        $this->toast('success', __('jobs.restored'));

        return to_route('jobs.show', $job);
    }

    /**
     * This job is not the same as the others in its group.
     */
    public function separate(JobPosting $job): RedirectResponse
    {
        Gate::authorize('separate', $job);

        if ($this->groups->of($job)->count() > 1) {
            JobSeparation::query()->createOrFirst(['job_posting_id' => $job->id]);
            $this->toast('success', __('jobs.same.separated'));
        }

        return back();
    }

    /**
     * It was the same after all.
     */
    public function unite(JobPosting $job): RedirectResponse
    {
        Gate::authorize('separate', $job);

        JobSeparation::query()->where('job_posting_id', $job->id)->delete();
        $this->toast('success', __('jobs.same.united'));

        return back();
    }

    /**
     * @param  array<int, int>  $found  The job that was found, by the key of its group
     * @return list<array<string, mixed>>
     */
    private function listed(array $found): array
    {
        $groups = $this->groups->members(
            array_keys($found),
            [
                'id', 'user_id', 'job_feed_id', 'group_id', 'source', 'url', 'closed_at', 'expires_at', 'published_at', 'created_at',
                ...array_diff(JobPosting::ADVERT, ['description']),
            ],
            [
                'fit' => fn (Relation $query) => $query->select(self::columns(['score', 'recommendation', 'profile_version', 'advert_hash'])),
                'fitRequest' => fn (Relation $query) => $query->select(self::columns(['assessed_at', 'helper_task_id'])),
                'fitRequest.helperTask:id,user_id,state,error_code,ai_provider',
            ],
        );

        // Descriptions are long. Only a score needs them.
        $scored = [];

        foreach ($groups as $group) {
            foreach ($group as $job) {
                if ($job->fit !== null) {
                    $scored[$job->id] = $job;
                }
            }
        }

        foreach (JobPosting::query()->whereKey(array_keys($scored))->pluck('description', 'id') as $id => $description) {
            $scored[$id]->setAttribute('description', $description);
        }

        $applied = Application::query()
            ->whereIn('job_posting_id', array_merge(...array_map(fn (Collection $group) => $group->modelKeys(), array_values($groups))))
            ->pluck('id', 'job_posting_id');
        $profileVersion = CareerProfile::current()->version();
        $rows = [];

        foreach ($found as $key => $id) {
            $group = $groups[$key];
            $open = $group->filter(fn (JobPosting $job) => $job->isOpen());
            $job = $open->find($id) ?? $open->first() ?? $group->find($id);

            if ($job === null) {
                continue;
            }

            $fitted = self::newest($group, 'fit');
            $rows[] = [
                ...$job->only(['id', 'source', 'title', 'company', 'location', 'country', 'work_mode', 'closed_at']),
                ...$job->only(['salary_min', 'salary_max', 'salary_currency', 'salary_period']),
                'added_at' => $group->min('created_at'),
                'expired' => $job->isExpired(),
                'old' => $job->isOld(),
                // Applying to one counts for the whole group.
                'application_id' => $group->map(fn (JobPosting $member) => $applied->get($member->id))->filter()->first(),
                'sources' => $group->map(fn (JobPosting $member) => $member->only(['id', 'source', 'url']))->values(),
                'fit' => $fitted?->fit === null ? null : [
                    ...$fitted->fit->only(['score', 'recommendation']),
                    'outdated' => $fitted->fit->isOutdated($profileVersion, $fitted),
                ],
                'fit_task' => self::fitTask(self::newest($group, 'fitRequest')),
            ];
        }

        return $rows;
    }

    /**
     * The job of a group with the newest assessment.
     *
     * @param  Collection<int, JobPosting>  $group
     * @param  'fit'|'fitRequest'  $relation
     */
    private static function newest(Collection $group, string $relation): ?JobPosting
    {
        return $group->filter(fn (JobPosting $job) => $job->{$relation} !== null)->sortByDesc(fn (JobPosting $job) => $job->{$relation}->id)->first();
    }

    /**
     * The newest request about the fit, while it has no answer. A page that
     * offers the other AI also says how the AIs are.
     *
     * @return array<string, mixed>|null
     */
    private static function fitTask(?JobPosting $job, ?AiChoice $ai = null): ?array
    {
        $request = $job?->fitRequest;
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
