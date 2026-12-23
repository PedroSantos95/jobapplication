<?php

namespace App\Models;

use App\Enums\JobFeedProblem;
use App\Enums\JobSource;
use App\JobFeeds\ItJobs;
use App\JobFeeds\JobFeedReader;
use App\Models\Scopes\OwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A source of jobs that all users share, with its last run. Only
 * ImportJobFeed runs it.
 *
 * @phpstan-type Counts array{read: int, created: int, updated: int, closed: int, skipped: int}
 *
 * @property int $id
 * @property JobSource $source
 * @property CarbonImmutable|null $started_at Of the last run.
 * @property CarbonImmutable|null $finished_at Of the last run. Empty while it goes on.
 * @property JobFeedProblem|null $problem Of the last run. Empty when it read everything.
 * @property Counts|null $counts Of the last run.
 * @property int $failures In a row.
 * @property CarbonImmutable|null $next_run_at Empty means as soon as possible.
 */
#[Fillable(['source'])]
class JobFeed extends Model
{
    /** For longer than any run takes. After this it must have been killed. */
    public const int MAX_MINUTES = 30;

    public static function of(JobSource $source): self
    {
        $feed = self::query()->createOrFirst(['source' => $source]);

        return $feed->wasRecentlyCreated ? $feed->refresh() : $feed;
    }

    /**
     * Its shared jobs, also without a current person. Jobs of a person are
     * never in a feed.
     *
     * @return HasMany<JobPosting, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(JobPosting::class)->withoutGlobalScope(OwnerScope::class);
    }

    public function reader(): JobFeedReader
    {
        return match ($this->source) {
            JobSource::ItJobs => app(ItJobs::class),
            default => throw new LogicException("{$this->source->value} is not a feed."),
        };
    }

    public function isOn(): bool
    {
        return AppSetting::isOn($this->setting());
    }

    public function turn(bool $on, User $by): void
    {
        AppSetting::turn($this->setting(), $on, $by);

        if ($on) {
            $this->ask();
        }
    }

    public function lastChange(): ?AppSettingChange
    {
        return AppSetting::lastChange($this->setting());
    }

    /**
     * Run the next time the schedule looks, without waiting any longer.
     */
    public function ask(): void
    {
        $this->forceFill(['next_run_at' => null])->save();
    }

    public function isDue(): bool
    {
        return $this->isOn() && $this->reader()->isConfigured() && ($this->next_run_at === null || $this->next_run_at->isPast());
    }

    public function isRunning(): bool
    {
        return $this->started_at !== null
            && $this->finished_at === null
            && $this->started_at->isAfter(now()->subMinutes(self::MAX_MINUTES));
    }

    private function setting(): string
    {
        return "{$this->source->value}_enabled";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => JobSource::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'problem' => JobFeedProblem::class,
            'counts' => 'array',
            'next_run_at' => 'datetime',
        ];
    }
}
