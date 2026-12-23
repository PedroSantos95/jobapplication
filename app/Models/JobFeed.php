<?php

namespace App\Models;

use App\Enums\JobFeedProblem;
use App\Enums\JobSource;
use App\JobFeeds\Ashby;
use App\JobFeeds\CompanyPage;
use App\JobFeeds\Greenhouse;
use App\JobFeeds\ItJobs;
use App\JobFeeds\JobFeedReader;
use App\JobFeeds\Lever;
use App\Models\Scopes\OwnerScope;
use App\Support\CompanyLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A source of jobs that all users share, with its last run. Only
 * ImportJobFeed runs it.
 *
 * One such as ITJobs is turned on by an administrator. One of a company is on
 * while somebody follows it.
 *
 * @phpstan-type Counts array{read: int, created: int, updated: int, closed: int, skipped: int}
 *
 * @property int $id
 * @property JobSource $source
 * @property string $board The company at the source, as in CompanyLink. Empty for a whole site.
 * @property string $board_key The same for every way to write the board.
 * @property string|null $name Of the company.
 * @property CarbonImmutable|null $started_at Of the last run.
 * @property CarbonImmutable|null $finished_at Of the last run. Empty while it goes on.
 * @property JobFeedProblem|null $problem Of the last run. Empty when it read everything.
 * @property Counts|null $counts Of the last run.
 * @property int $failures In a row.
 * @property CarbonImmutable|null $next_run_at Empty means as soon as possible.
 */
#[Fillable(['source', 'board', 'board_key', 'name'])]
class JobFeed extends Model
{
    /** For longer than any run takes. After this it must have been killed. */
    public const int MAX_MINUTES = 30;

    public static function of(JobSource $source): self
    {
        $feed = self::query()->createOrFirst(['source' => $source, 'board_key' => '']);

        return $feed->wasRecentlyCreated ? $feed->refresh() : $feed;
    }

    /**
     * The one feed of a company, whoever follows it.
     */
    public static function ofCompany(CompanyLink $link, string $name): self
    {
        $feed = self::query()->createOrFirst(
            ['source' => $link->source, 'board_key' => $link->key()],
            ['board' => $link->board, 'name' => $name],
        );

        return $feed->wasRecentlyCreated ? $feed->refresh() : $feed;
    }

    /**
     * Those whose time may have come, the ones that wait longest first.
     *
     * @return Collection<int, self>
     */
    public static function waiting(): Collection
    {
        return self::query()
            ->where(fn (Builder $query) => $query->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()))
            ->where(fn (Builder $query) => $query->where('board_key', '')->orWhereIn('id', DB::table('followed_companies')->select('job_feed_id')))
            ->orderByRaw('next_run_at is not null')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->get();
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
        return $this->isCompany() ? self::companyPage($this->source, $this->board, (string) $this->name) : match ($this->source) {
            JobSource::ItJobs => app(ItJobs::class),
            default => throw new LogicException("{$this->source->value} is not a feed."),
        };
    }

    public static function companyPage(JobSource $source, string $board, string $name = ''): CompanyPage
    {
        return match ($source) {
            JobSource::Greenhouse => new Greenhouse($board, $name),
            JobSource::Lever => new Lever($board, $name),
            JobSource::Ashby => new Ashby($board, $name),
            default => throw new LogicException("{$source->value} has no companies."),
        };
    }

    public function isCompany(): bool
    {
        return $this->board_key !== '';
    }

    /** The page of the company, for people. */
    public function address(): string
    {
        return self::companyPage($this->source, $this->board)->address();
    }

    public function isOn(): bool
    {
        // Only whether anybody does, never who.
        return $this->isCompany()
            ? DB::table('followed_companies')->where('job_feed_id', $this->id)->exists()
            : AppSetting::isOn($this->setting());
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
        return $this->isCompany()
            ? throw new LogicException('Following turns the feed of a company on.')
            : "{$this->source->value}_enabled";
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
