<?php

namespace App\Support;

use App\Enums\PostedWithin;
use App\Models\Application;
use App\Models\FitAssessment;
use App\Models\JobArchive;
use App\Models\JobPosting;
use App\Models\SavedJobSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Finds jobs for the list of the current person. The same job from two
 * sources counts once: a group is found when one of its open jobs fits every
 * filter. What the person did, such as archiving, counts for the whole group.
 */
class JobList
{
    public const int PER_PAGE = 25;

    public function __construct(private JobGroups $groups) {}

    /**
     * One page of groups. A page after the last one gives the last one.
     *
     * @return array{groups: array<int, int>, total: int, page: int, pages: int} The job that was found, by the key of its group
     */
    public function page(JobFilters $filters, bool $archived, bool $byFit, int $page): array
    {
        $found = $this->found($filters, $archived)->selectRaw('min(job_postings.created_at) as added, min(job_postings.id) as job_id');
        $query = DB::query()->fromSub($found, 'found')->select(['found.*'])->selectRaw('count(*) over () as total');

        if ($byFit) {
            // Those without a score come last.
            $query->leftJoinSub($this->scores(), 'scores', 'scores.group_key', '=', 'found.group_key')
                ->orderByRaw('scores.score is null')
                ->orderByDesc('scores.score');
        }

        $query->orderByDesc('added')->orderByDesc('job_id')->limit(self::PER_PAGE);
        $page = max(1, $page);
        $rows = (clone $query)->offset(($page - 1) * self::PER_PAGE)->get();

        if ($rows->isEmpty() && $page > 1) {
            $total = DB::query()->fromSub($found, 'found')->count();
            $page = max(1, (int) ceil($total / self::PER_PAGE));
            $rows = $query->offset(($page - 1) * self::PER_PAGE)->get();
        }

        $total = (int) ($rows->first()->total ?? 0);

        return [
            'groups' => $rows->mapWithKeys(fn (object $row) => [(int) $row->group_key => (int) $row->job_id])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ];
    }

    /**
     * How many jobs of a saved search came since its last visit. One that was
     * already here from another source is not new.
     */
    public function countNew(SavedJobSearch $search): int
    {
        $known = $this->keys($this->groups->visible()->where('group_id', '>', 0)->where('id', '<=', $search->last_seen_job_id));

        return DB::query()->fromSub(
            $this->found($search->jobFilters(), archived: false)
                ->where('job_postings.id', '>', $search->last_seen_job_id)
                ->whereNotIn($this->groups->key(), $known),
            'found',
        )->count();
    }

    public function countArchived(): int
    {
        return $this->keys($this->archived())->distinct()->count($this->groups->key());
    }

    /**
     * The groups with a job that fits, as `group_key`.
     *
     * @return Builder<JobPosting>
     */
    private function found(JobFilters $filters, bool $archived): Builder
    {
        $key = $this->groups->key();
        $query = $this->groups->visible()->select($this->groups->key('group_key'))->groupBy('group_key');
        $has = fn (Builder $jobs, bool $wanted = true) => $query->whereIn($key, $this->keys($jobs), not: ! $wanted);

        $has($this->archived(), $archived);

        // Nothing the person archived is hidden from the archive.
        if (! $filters->closed && ! $archived) {
            $query->whereNull('closed_at')->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        }

        foreach (SearchText::terms((string) $filters->q) as $term) {
            $query->whereRaw("search_text like ? escape '!'", [SearchText::pattern($term)]);
        }

        foreach (SearchText::terms((string) $filters->exclude) as $term) {
            $query->havingRaw("max(case when search_text like ? escape '!' then 1 else 0 end) = 0", [SearchText::pattern($term)]);
        }

        if ($filters->location !== null) {
            $query->whereRaw("search_place like ? escape '!'", [SearchText::pattern(SearchText::fold($filters->location))]);
        }

        if ($filters->workModes !== []) {
            $query->whereIn('work_mode', $filters->workModes);
        }

        if ($filters->sources !== []) {
            $query->whereIn('source', $filters->sources);
        }

        if ($filters->postedWithin !== null) {
            // Without a date of its own, a job counts from when it was added.
            $query->whereRaw('coalesce(published_at, job_postings.created_at) >= ?', [now()->subDays(match ($filters->postedWithin) {
                PostedWithin::Day => 1,
                PostedWithin::Week => 7,
                PostedWithin::Month => 30,
            })->toDateTimeString()]);
        }

        if ($filters->salary !== null) {
            $query->where(fn (Builder $query) => $query
                ->where('yearly_salary', '>=', $filters->salary)
                ->when($filters->unknownSalary, fn (Builder $query) => $query->orWhereNull('yearly_salary')));
        }

        if ($filters->score !== null) {
            $query->whereIn($key, DB::query()->fromSub($this->scores(), 'scores')->where('score', '>=', $filters->score)->select('group_key'));
        }

        if ($filters->applied !== null) {
            $has($this->groups->visible()->whereIn('job_postings.id', Application::query()->applied()->select('job_posting_id')), $filters->applied);
        }

        return $query;
    }

    /**
     * @return Builder<JobPosting>
     */
    private function archived(): Builder
    {
        return $this->groups->visible()->whereIn('job_postings.id', JobArchive::query()->select('job_posting_id'));
    }

    /**
     * @param  Builder<JobPosting>  $jobs
     * @return Builder<JobPosting>
     */
    private function keys(Builder $jobs): Builder
    {
        return $jobs->select($this->groups->key());
    }

    /**
     * The newest score of each group, as `group_key` and `score`.
     */
    private function scores(): QueryBuilder
    {
        $newest = $this->groups->visible()
            ->joinSub(FitAssessment::query()->whereNotNull('assessed_at')->select(['id as fit_id', 'job_posting_id']), 'fits', 'fits.job_posting_id', '=', 'job_postings.id')
            ->select($this->groups->key('group_key'))
            ->selectRaw('max(fits.fit_id) as fit_id')
            ->groupBy('group_key');

        return DB::table('fit_assessments')
            ->joinSub($newest, 'newest', 'newest.fit_id', '=', 'fit_assessments.id')
            ->select(['newest.group_key', 'fit_assessments.score']);
    }
}
