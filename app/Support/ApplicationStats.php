<?php

namespace App\Support;

use App\Enums\ApplicationState;
use App\Enums\StatsDimension;
use App\Enums\StatsMeasure;
use App\Enums\StatsPeriod;
use App\Models\Application;
use App\Models\ApplicationApproval;
use App\Models\ApplicationDraft;
use App\Models\ApplicationEvent;
use App\Models\FitAssessment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;

/**
 * The results of the applications of the current person. The numbers and the
 * lists behind them both come from here, so they always agree. The README
 * defines each measure.
 *
 * Everything is worked out from Application::standingEvents() each time, so a
 * corrected state corrects the numbers. An application belongs to the period
 * in which it was sent, whenever the answer came. Days are those of Lisbon.
 *
 * @phpstan-type Row array{
 *     application: Application,
 *     sent_at: CarbonImmutable,
 *     replied_at: CarbonImmutable|null,
 *     sent_on: string,
 *     replied_on: string|null,
 *     measures: list<StatsMeasure>,
 *     groups: array<string, string>,
 * }
 * @phpstan-type Counts array<string, int>
 */
class ApplicationStats
{
    /** With fewer applications, a rate says too little to compare. */
    public const int COMPARE_FROM = 10;

    /** With fewer answers, their median says too little. */
    public const int MEDIAN_FROM = 5;

    private const string TIME_ZONE = 'Europe/Lisbon';

    /** @var list<ApplicationState> */
    private const array ANSWERS = [
        ApplicationState::Replied, ApplicationState::Interview, ApplicationState::Offer, ApplicationState::Rejected,
    ];

    public function __construct(private JobGroups $groups) {}

    public static function hasSent(): bool
    {
        return self::sent()->get()->contains(fn (Application $application) => self::sending($application->standingEvents()) !== null);
    }

    /**
     * @return array{
     *     period: StatsPeriod,
     *     counts: Counts,
     *     median_days: float|null,
     *     weeks: list<array{start: string, sent: int, replied: int}>,
     *     groups: array<string, list<array{key: string, counts: Counts}>>,
     *     compare_from: int,
     *     median_from: int,
     * }
     */
    public function summary(StatsPeriod $period): array
    {
        $rows = $this->rows($period);
        $groups = [];

        foreach (StatsDimension::cases() as $dimension) {
            $groups[$dimension->value] = [];

            foreach ($dimension->groups() as $key) {
                $found = array_filter($rows, fn (array $row) => $row['groups'][$dimension->value] === $key);

                if ($found !== []) {
                    $groups[$dimension->value][] = ['key' => $key, 'counts' => $this->counts($found)];
                }
            }
        }

        return [
            'period' => $period,
            'counts' => $this->counts($rows),
            'median_days' => $this->medianDays($rows),
            'weeks' => $this->weeks($rows, $period),
            'groups' => $groups,
            'compare_from' => self::COMPARE_FROM,
            'median_from' => self::MEDIAN_FROM,
        ];
    }

    /**
     * The applications behind one number of the summary, the last sent first.
     *
     * @param  array{StatsDimension, string}|null  $group  Only those of this group
     * @param  string|null  $week  The Monday of the week they were sent in, or of the first answer when counting those
     * @return list<Row>
     */
    public function behind(StatsPeriod $period, StatsMeasure $measure, ?array $group = null, ?string $week = null): array
    {
        $rows = array_filter($this->rows($period), fn (array $row) => in_array($measure, $row['measures'], true)
            && ($group === null || $row['groups'][$group[0]->value] === $group[1])
            && ($week === null || $week === self::weekOf($measure === StatsMeasure::Sent ? $row['sent_on'] : (string) $row['replied_on'])));
        usort($rows, fn (array $a, array $b) => [$b['sent_on'], $b['application']->id] <=> [$a['sent_on'], $a['application']->id]);

        return $rows;
    }

    /**
     * @return list<Row>
     */
    private function rows(StatsPeriod $period): array
    {
        $from = $this->firstDay($period);
        $languages = ApplicationDraft::query()
            ->whereIn('id', ApplicationApproval::query()->select('application_draft_id'))
            ->get(['id', 'user_id', 'application_id', 'language'])
            ->keyBy('application_id');
        $scores = $this->scores();
        $rows = [];

        foreach (self::sent()->with('jobPosting:id,source')->get() as $application) {
            $events = $application->standingEvents();
            $position = self::sending($events);

            if ($position === null) {
                continue;
            }

            $sent = $events[$position];
            $sentOn = self::dayOf($sent->occurred_at);

            if ($from !== null && $sentOn < $from) {
                continue;
            }

            $answers = array_values(array_filter(
                array_slice($events, $position + 1),
                fn (ApplicationEvent $event) => in_array($event->to_state, self::ANSWERS, true),
            ));
            // An answer may be recorded after a later one.
            $repliedAt = collect($answers)->map(fn (ApplicationEvent $event) => $event->occurred_at)->min();
            $reached = array_map(fn (ApplicationEvent $event) => $event->to_state, $answers);
            $rows[] = [
                'application' => $application,
                'sent_at' => $sent->occurred_at,
                'replied_at' => $repliedAt,
                'sent_on' => $sentOn,
                'replied_on' => $repliedAt === null ? null : self::dayOf($repliedAt),
                'measures' => array_values(array_filter(StatsMeasure::cases(), fn (StatsMeasure $measure) => match ($measure) {
                    StatsMeasure::Sent => true,
                    StatsMeasure::Replied => $answers !== [],
                    StatsMeasure::Interview => in_array(ApplicationState::Interview, $reached, true),
                    StatsMeasure::Offer => in_array(ApplicationState::Offer, $reached, true),
                    StatsMeasure::Rejected => in_array(ApplicationState::Rejected, $reached, true),
                })),
                'groups' => [
                    StatsDimension::Source->value => $application->jobPosting->source->value ?? StatsDimension::UNKNOWN,
                    StatsDimension::SentVia->value => $sent->sent_via->value ?? StatsDimension::UNKNOWN,
                    // Of the version that was sent, not the one asked for last.
                    StatsDimension::Language->value => ($languages->get($application->id)->language ?? $application->language)->value,
                    StatsDimension::Fit->value => self::range($this->scoreOn($sentOn, $scores[$application->job_posting_id] ?? [])),
                ],
            ];
        }

        return $rows;
    }

    /**
     * Those that were sent at some point, also if that was corrected later.
     *
     * @return Builder<Application>
     */
    private static function sent(): Builder
    {
        return Application::query()
            ->select(['id', 'user_id', 'job_posting_id', 'job_title', 'job_company', 'state', 'language', 'created_at'])
            ->whereHas('events', fn (Builder $events) => $events->where('to_state', ApplicationState::Sent))
            ->with('events');
    }

    /**
     * Where the sending is in the events that stand, if it was sent.
     *
     * @param  list<ApplicationEvent>  $events
     */
    private static function sending(array $events): ?int
    {
        return array_find_key($events, fn (ApplicationEvent $event) => $event->to_state === ApplicationState::Sent);
    }

    /**
     * Every assessment of the jobs with an application, the oldest first, by
     * the ID of the job. One of the same job from another source counts too.
     *
     * @return array<int, list<array{day: string, score: int|null}>>
     */
    private function scores(): array
    {
        $applied = fn () => $this->groups->visible()->whereIn('job_postings.id', Application::query()->select('job_posting_id'));
        $byGroup = [];
        $assessed = $this->groups->visible()
            ->joinSub(
                FitAssessment::query()->whereNotNull('assessed_at')->select(['id as fit_id', 'job_posting_id', 'score', 'assessed_at']),
                'fits', 'fits.job_posting_id', '=', 'job_postings.id',
            )
            ->whereIn($this->groups->key(), $applied()->select($this->groups->key()))
            ->select($this->groups->key('group_key'))
            ->addSelect(['fits.score', 'fits.assessed_at'])
            ->orderBy('fits.fit_id')
            ->toBase()
            ->get();

        foreach ($assessed as $fit) {
            $byGroup[(int) $fit->group_key][] = [
                'day' => self::dayOf(CarbonImmutable::parse($fit->assessed_at, 'UTC')),
                'score' => $fit->score === null ? null : (int) $fit->score,
            ];
        }

        return $applied()->select('job_postings.id')->addSelect($this->groups->key('group_key'))->toBase()->get()
            ->mapWithKeys(fn (object $job) => [(int) $job->id => $byGroup[(int) $job->group_key] ?? []])
            ->all();
    }

    /**
     * What the person could know when they sent it, so a later assessment
     * does not move an old application to another range.
     *
     * @param  list<array{day: string, score: int|null}>  $scores
     */
    private function scoreOn(string $day, array $scores): ?int
    {
        return array_last(array_filter($scores, fn (array $fit) => $fit['day'] <= $day))['score'] ?? null;
    }

    private static function range(?int $score): string
    {
        return match (true) {
            $score === null => StatsDimension::UNKNOWN,
            $score >= FitScore::APPLY_FROM => 'high',
            $score >= FitScore::MAYBE_FROM => 'medium',
            default => 'low',
        };
    }

    /**
     * @param  array<int, Row>  $rows
     * @return Counts
     */
    private function counts(array $rows): array
    {
        $counts = [];

        foreach (StatsMeasure::cases() as $measure) {
            $counts[$measure->value] = count(array_filter($rows, fn (array $row) => in_array($measure, $row['measures'], true)));
        }

        return $counts;
    }

    /**
     * Calendar days from the sending to the first answer, of those with one.
     *
     * @param  list<Row>  $rows
     */
    private function medianDays(array $rows): ?float
    {
        $days = collect($rows)->filter(fn (array $row) => $row['replied_on'] !== null)
            ->map(fn (array $row) => (int) Date::parse($row['sent_on'], 'UTC')->diffInDays(Date::parse((string) $row['replied_on'], 'UTC')));

        return $days->count() < self::MEDIAN_FROM ? null : (float) $days->median();
    }

    /**
     * Every week from the start of the period, or from the first sending, to
     * this one. Weeks start on Monday, and the first may be cut by the period.
     *
     * @param  list<Row>  $rows
     * @return list<array{start: string, sent: int, replied: int}>
     */
    private function weeks(array $rows, StatsPeriod $period): array
    {
        if ($rows === []) {
            return [];
        }

        $sent = collect($rows)->countBy(fn (array $row) => self::weekOf($row['sent_on']));
        $replied = collect($rows)->filter(fn (array $row) => $row['replied_on'] !== null)
            ->countBy(fn (array $row) => self::weekOf((string) $row['replied_on']));
        $week = self::weekOf($this->firstDay($period) ?? min(array_column($rows, 'sent_on')));
        $last = self::weekOf(FollowUps::today());
        $weeks = [];

        while ($week <= $last) {
            $weeks[] = ['start' => $week, 'sent' => $sent[$week] ?? 0, 'replied' => $replied[$week] ?? 0];
            $week = Date::parse($week, 'UTC')->addWeek()->toDateString();
        }

        return $weeks;
    }

    private function firstDay(StatsPeriod $period): ?string
    {
        $days = $period->days();

        return $days === null ? null : Date::parse(FollowUps::today(), 'UTC')->subDays($days - 1)->toDateString();
    }

    private static function dayOf(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::TIME_ZONE)->toDateString();
    }

    private static function weekOf(string $day): string
    {
        return Date::parse($day, 'UTC')->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }
}
