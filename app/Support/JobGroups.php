<?php

namespace App\Support;

use App\Models\JobPosting;
use App\Models\JobSeparation;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Grammar;

/**
 * The jobs that are the same, as the current person sees them. MergeJobs
 * decides which are, and the person may take one out.
 *
 * Every group has a number, its key. It is the ID of one of its jobs, and
 * negative for a job the person separated, so it never meets the others.
 */
class JobGroups
{
    /**
     * The jobs that belong in the lists of the person. Everything here starts
     * from them, so a group never shows one they would not see alone.
     *
     * @return Builder<JobPosting>
     */
    public function visible(): Builder
    {
        return JobPosting::query()->listed();
    }

    /**
     * For a query on job_postings.
     */
    public function key(?string $as = null): Expression
    {
        // Numbers from our own table, so they can be in the text of the query.
        $alone = implode(',', $this->separated());
        $key = 'coalesce(job_postings.group_id, job_postings.id)';
        $key = $alone === '' ? $key : "case when job_postings.id in ({$alone}) then -job_postings.id else {$key} end";

        return new class($as === null ? $key : "{$key} as {$as}") implements Expression
        {
            public function __construct(private string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    /**
     * The visible jobs of these groups, by key, the oldest first.
     *
     * @param  list<int>  $keys
     * @param  list<string>  $columns  With `id` and `group_id`
     * @param  array<array-key, mixed>  $with
     * @return array<int, Collection<int, JobPosting>>
     */
    public function members(array $keys, array $columns = ['*'], array $with = []): array
    {
        $separated = $this->separated();
        $groups = array_fill_keys($keys, []);
        // Two queries, because with `or` a database may read every job.
        $jobs = fn (string $column, array $ids) => $this->visible()->select($columns)->with($with)->whereIn($column, $ids)->get();
        $jobs = $jobs('id', array_map(abs(...), $keys))->merge($jobs('group_id', $keys))->sortBy('id');

        foreach ($jobs as $job) {
            $key = self::keyOf($job, $separated);

            if (isset($groups[$key])) {
                $groups[$key][] = $job;
            }
        }

        return array_map(fn (array $jobs) => new Collection($jobs), $groups);
    }

    /**
     * This job and the others that are the same.
     *
     * @return Collection<int, JobPosting>
     */
    public function of(JobPosting $job): Collection
    {
        $key = self::keyOf($job, $this->separated());
        $members = $this->members([$key])[$key];

        // One that was opened by its address may not be in the list.
        return $members->contains($job) ? $members : $members->push($job);
    }

    public function isSeparated(JobPosting $job): bool
    {
        return in_array($job->id, $this->separated(), true);
    }

    /**
     * @param  list<int>  $separated
     */
    private static function keyOf(JobPosting $job, array $separated): int
    {
        return in_array($job->id, $separated, true) ? -$job->id : $job->groupKey();
    }

    /**
     * @return list<int>
     */
    private function separated(): array
    {
        return array_map(intval(...), array_values(JobSeparation::query()->pluck('job_posting_id')->all()));
    }
}
