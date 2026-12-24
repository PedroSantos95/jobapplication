<?php

namespace App\Actions;

use App\Models\JobPosting;
use App\Models\JobSeparation;
use App\Support\SameJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The only place that decides which jobs are the same. It writes `group_id`
 * and nothing else, so every job stays as its source gave it.
 *
 * Shared jobs are grouped for everybody. The jobs of a person join the groups
 * of shared jobs and never change them. Two jobs of one source are never the
 * same, because the source says they are two.
 */
class MergeJobs
{
    /** A company with more adverts for one title is not worth comparing. */
    private const int MAX_COMPARED = 50;

    /**
     * Find the others that are the same as a new or changed job.
     */
    public function place(JobPosting $job): void
    {
        if (! $job->isShared() && JobSeparation::query()->where('job_posting_id', $job->id)->exists()) {
            return;
        }

        foreach ($this->sameLink($job) as $other) {
            $this->join($job, $other);
        }

        foreach ($this->sameAdvert($job) as $other) {
            $this->join($job, $other);
        }
    }

    /**
     * Compare the jobs of the current person with the shared ones, after an
     * import changed those.
     */
    public function placeOwn(): void
    {
        $own = fn (): Builder => JobPosting::query()->whereNotNull('user_id');

        // The group they were in may have joined another.
        foreach ($own()->whereColumn('group_id', '!=', 'id')->get(['id', 'user_id', 'group_id']) as $job) {
            $first = JobPosting::query()->find($job->group_id, ['id', 'group_id']);

            if ($first !== null && $first->groupKey() !== $job->group_id) {
                $this->move([$job->id], $first->groupKey());
            }
        }

        $own()
            ->where(fn (Builder $query) => $query
                ->whereIn('normalized_url', JobPosting::shared()->whereNotNull('normalized_url')->select('normalized_url'))
                ->orWhereIn('match_key', JobPosting::shared()->whereNotNull('match_key')->select('match_key')))
            ->orderBy('id')
            ->get()
            ->each(fn (JobPosting $job) => $this->place($job));
    }

    /**
     * @return Collection<int, JobPosting>
     */
    private function sameLink(JobPosting $job): Collection
    {
        if ($job->normalized_url === null) {
            return new Collection;
        }

        $found = $this->others($job)->where('normalized_url', $job->normalized_url)->limit(self::MAX_COMPARED)->get();

        // A link that one source gives to several jobs is not the link of a job.
        return $found->contains('source', $job->source) ? new Collection : $this->oneOfEachSource($found);
    }

    /**
     * @return Collection<int, JobPosting>
     */
    private function sameAdvert(JobPosting $job): Collection
    {
        if ($job->match_key === null) {
            return new Collection;
        }

        return $this->oneOfEachSource($this->others($job)
            ->where('match_key', $job->match_key)
            ->where('source', '!=', $job->source)
            ->limit(self::MAX_COMPARED)
            ->get()
            ->filter(fn (JobPosting $other) => SameJob::matches($job, $other)));
    }

    /**
     * The shared jobs for a shared one. For one of a person, also their own,
     * without those they separated.
     *
     * @return Builder<JobPosting>
     */
    private function others(JobPosting $job): Builder
    {
        return $this->pool($job)
            ->whereKeyNot($job->id)
            ->unless($job->isShared(), fn (Builder $query) => $query->whereNotIn('id', JobSeparation::query()->select('job_posting_id')))
            ->orderBy('id');
    }

    /**
     * @return Builder<JobPosting>
     */
    private function pool(JobPosting $job): Builder
    {
        return $job->isShared() ? JobPosting::shared() : JobPosting::query();
    }

    /**
     * With two from the same source there is no telling which one it is.
     *
     * @param  Collection<int, JobPosting>  $jobs
     * @return Collection<int, JobPosting>
     */
    private function oneOfEachSource(Collection $jobs): Collection
    {
        $counts = $jobs->countBy(fn (JobPosting $job) => $job->source->value);

        return $jobs->filter(fn (JobPosting $job) => $counts[$job->source->value] === 1);
    }

    private function join(JobPosting $job, JobPosting $other): void
    {
        $job->refresh();
        $keys = [$job->groupKey(), $other->refresh()->groupKey()];

        if ($keys[0] === $keys[1]) {
            return;
        }

        $members = $this->pool($job)
            ->where(fn (Builder $query) => $query
                ->whereIn('group_id', $keys)
                ->orWhere(fn (Builder $query) => $query->whereNull('group_id')->whereIn('id', $keys)))
            ->get(['id', 'user_id', 'job_feed_id', 'source', 'group_id']);
        $shared = $members->filter(fn (JobPosting $member) => $member->isShared());
        $sharedKeys = $shared->map(fn (JobPosting $member) => $member->groupKey())->unique()->values();

        if ($members->unique(fn (JobPosting $member) => $member->source->value)->count() !== $members->count()) {
            return;
        }

        if ($job->isShared()) {
            $this->move($members->modelKeys(), min($keys));
        } elseif ($sharedKeys->count() < 2) {
            // The person cannot join two groups that everybody sees apart.
            $this->move($members->diff($shared)->modelKeys(), $sharedKeys->first() ?? min($keys));
        }
    }

    /**
     * Without the model, so an import does not count it as a change.
     *
     * @param  array<int, mixed>  $ids
     */
    private function move(array $ids, int $key): void
    {
        JobPosting::shared()->whereKey($ids)->toBase()->update(['group_id' => $key]);
        JobPosting::query()->whereNotNull('user_id')->whereKey($ids)->toBase()->update(['group_id' => $key]);
    }
}
