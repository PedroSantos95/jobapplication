<?php

namespace App\Actions;

use App\Enums\JobFeedProblem;
use App\JobFeeds\JobFeedRead;
use App\Models\JobFeed;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings the shared jobs of a feed up to date. The whole source is read before
 * anything is saved, and jobs are closed only when nothing went wrong.
 *
 * @phpstan-import-type Counts from JobFeed
 */
class ImportJobFeed
{
    private const int HOURS_BETWEEN_RUNS = 6;

    /** After a failure the wait starts at one hour and doubles up to this. */
    private const int MAX_WAIT_HOURS = 24;

    /** Saved together, so other requests can write in between. */
    private const int CHUNK = 100;

    public function __construct(private SaveJobPosting $jobs, private MergeJobs $merge, private CurrentUser $currentUser) {}

    /**
     * Run the feed if its time has come. False when it has not, or when it is
     * running already.
     */
    public function handle(JobFeed $feed): bool
    {
        $lock = Cache::lock("job-feed-{$feed->id}", JobFeed::MAX_MINUTES * 60);

        if (! $lock->get()) {
            return false;
        }

        try {
            // Another run may have just ended.
            if (! $feed->refresh()->isDue()) {
                return false;
            }

            $this->run($feed);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function run(JobFeed $feed): void
    {
        // The next one is set first, so a run that is killed is not repeated at once.
        $feed->forceFill(['started_at' => now(), 'finished_at' => null, 'next_run_at' => now()->addHour()])->save();
        $counts = ['read' => 0, 'created' => 0, 'updated' => 0, 'closed' => 0, 'skipped' => 0];

        try {
            $read = $feed->reader()->read();

            // Turned off while it was reading.
            if ($feed->isOn()) {
                $this->save($feed, $read, $counts);
            }
        } catch (Throwable $exception) {
            report($exception);
            $read = new JobFeedRead([], JobFeedProblem::Unexpected);
        }

        $failures = $read->problem === null ? 0 : $feed->failures + 1;
        $wait = $failures === 0
            ? self::HOURS_BETWEEN_RUNS * 3600
            : max(3600 * min(2 ** min($failures - 1, 10), self::MAX_WAIT_HOURS), $read->retryAfter ?? 0);

        $feed->forceFill([
            'finished_at' => now(),
            'problem' => $read->problem,
            'counts' => $counts,
            'failures' => $failures,
            'next_run_at' => now()->addSeconds($wait),
        ])->save();

        if ($read->jobs !== []) {
            rescue(fn () => $this->compareWithOwnJobs());
        }
    }

    /**
     * A person may already have some of these jobs from another place.
     */
    private function compareWithOwnJobs(): void
    {
        foreach (User::query()->lazyById() as $user) {
            $this->currentUser->run($user, fn () => $this->merge->placeOwn());
        }
    }

    /**
     * @param  Counts  $counts  Kept up to date, also when this fails halfway
     */
    private function save(JobFeed $feed, JobFeedRead $read, array &$counts): void
    {
        foreach (array_chunk($read->jobs, self::CHUNK, preserve_keys: true) as $chunk) {
            $now = DB::transaction(function () use ($feed, $chunk, $counts): array {
                foreach ($chunk as $id => $data) {
                    $counts['read']++;

                    try {
                        $job = $this->jobs->share($feed, (string) $id, $data);
                    } catch (ValidationException) {
                        // It lacks something every job needs.
                        $counts['skipped']++;

                        continue;
                    }

                    if ($job->wasRecentlyCreated) {
                        $counts['created']++;
                    } elseif ($job->wasChanged()) {
                        $counts['updated']++;
                    }
                }

                return $counts;
            });
            $counts = $now;
        }

        if ($read->problem === null) {
            $counts['closed'] = $this->close($feed, $read);
        }
    }

    /**
     * Mark the jobs the source no longer has. They are never deleted.
     */
    private function close(JobFeed $feed, JobFeedRead $read): int
    {
        $gone = $feed->jobs()
            ->whereNull('closed_at')
            ->pluck('external_id', 'id')
            ->reject(fn (?string $id) => isset($read->jobs[$id]))
            ->keys();

        foreach ($gone->chunk(500) as $ids) {
            $feed->jobs()->whereKey($ids->all())->update(['closed_at' => now()]);
        }

        return $gone->count();
    }
}
