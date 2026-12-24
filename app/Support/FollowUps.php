<?php

namespace App\Support;

use App\Actions\TrackApplication;
use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationState;
use App\Enums\ReminderKind;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\ApplicationReminder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Which applications need the person today. The automatic reminders are worked
 * out from the events each time, so whatever changes the state also changes
 * them. Only what the person decided is kept, in ApplicationReminder.
 *
 * Days are calendar days in Lisbon. It never changes an application.
 *
 * @phpstan-type FollowUp array{
 *     kind: string,
 *     application: array<string, mixed>,
 *     reminder_id: int|null,
 *     event_id: int|null,
 *     remind_on: string|null,
 *     note: string|null,
 *     interview_at: CarbonImmutable|null,
 *     sent_at: CarbonImmutable|null,
 *     waiting_days: int|null,
 * }
 */
class FollowUps
{
    /** Until the person chooses another number. */
    public const int DEFAULT_DAYS = 10;

    /** From this day on, it suggests closing the application instead. */
    public const int CLOSE_AFTER = 30;

    public const int MAX_DAYS = self::CLOSE_AFTER - 1;

    private const int INTERVIEW_DAYS = 7;

    private const string TIME_ZONE = 'Europe/Lisbon';

    public function __construct(private CurrentUser $user, private TrackApplication $tracking) {}

    public static function today(): string
    {
        return now(self::TIME_ZONE)->toDateString();
    }

    /**
     * How many days without an answer the person wants to wait.
     */
    public function days(): int
    {
        return $this->user->get()->follow_up_days ?? self::DEFAULT_DAYS;
    }

    /**
     * Interviews by time, then the reminders of the person by day, then the
     * applications without an answer, the oldest first.
     *
     * @return list<FollowUp>
     */
    public function due(): array
    {
        return [...$this->interviews(), ...$this->ownDue(), ...$this->unanswered()];
    }

    /**
     * For the page of the application: the automatic one, when it is time, and
     * every open one of the person.
     *
     * @return list<FollowUp>
     */
    public function of(Application $application): array
    {
        $automatic = $this->automatic($application);
        $own = $application->reminders
            ->filter(fn (ApplicationReminder $reminder) => $reminder->kind === ReminderKind::Own && $reminder->outcome === null)
            ->sortBy([['remind_on', 'asc'], ['id', 'asc']])
            ->map(fn (ApplicationReminder $reminder) => $this->own($application, $reminder));

        return [...($automatic === null ? [] : [$automatic]), ...$own->values()->all()];
    }

    /**
     * The automatic reminder of an application today, if there is one.
     *
     * @return FollowUp|null
     */
    public function automatic(Application $application): ?array
    {
        $events = $application->standingEvents();
        $sent = array_pop($events);

        // Anything after the sending, such as an answer or giving up, ends it.
        if ($sent?->to_state !== ApplicationState::Sent) {
            return null;
        }

        $waiting = $this->daysSince($sent->occurred_at);

        if ($waiting < $this->days()) {
            return null;
        }

        $kind = $waiting >= self::CLOSE_AFTER ? ReminderKind::Close : ReminderKind::FollowUp;
        $eventId = $this->original($application, $sent)->id;
        $decisions = $application->reminders->where('event_id', $eventId);

        // Postponing counts for both kinds, and the rest only for its own.
        if ($decisions->contains(fn (ApplicationReminder $decision) => $decision->outcome === null
            ? $decision->remind_on > self::today()
            : $decision->kind === $kind)) {
            return null;
        }

        return $this->item($kind->value, $application, [
            'event_id' => $eventId,
            'sent_at' => $sent->occurred_at,
            'waiting_days' => $waiting,
        ]);
    }

    /**
     * @return list<FollowUp>
     */
    private function interviews(): array
    {
        $from = Date::parse(self::today(), self::TIME_ZONE)->toImmutable();
        $until = $from->addDays(self::INTERVIEW_DAYS + 1);
        $found = [];

        $applications = $this->applications()
            ->whereNotIn('state', [ApplicationState::Rejected, ApplicationState::Withdrawn])
            ->whereHas('events', fn (Builder $events) => $events
                ->where('interview_at', '>=', $from->utc())
                ->where('interview_at', '<', $until->utc()))
            ->get();

        foreach ($applications as $application) {
            $times = collect($application->standingEvents())
                ->map(fn (ApplicationEvent $event) => $event->interview_at)
                ->filter(fn (?CarbonImmutable $time) => $time !== null && $time >= $from && $time < $until)
                // A second event about the same interview.
                ->unique(fn (?CarbonImmutable $time) => $time?->getTimestamp());

            foreach ($times as $time) {
                $found[] = $this->item('interview', $application, ['interview_at' => $time]);
            }
        }

        usort($found, fn (array $a, array $b) => $a['interview_at'] <=> $b['interview_at']);

        return $found;
    }

    /**
     * @return list<FollowUp>
     */
    private function ownDue(): array
    {
        /** @var Collection<int, ApplicationReminder> $reminders */
        $reminders = ApplicationReminder::query()
            ->where('kind', ReminderKind::Own)
            ->whereNull('outcome')
            ->where('remind_on', '<=', self::today())
            ->orderBy('remind_on')
            ->orderBy('id')
            ->get();
        $applications = $this->applications()->findMany($reminders->pluck('application_id')->unique())->keyBy('id');

        return array_map(
            fn (ApplicationReminder $reminder) => $this->own($applications->findOrFail($reminder->application_id), $reminder),
            array_values($reminders->all()),
        );
    }

    /**
     * @return list<FollowUp>
     */
    private function unanswered(): array
    {
        $found = [];

        foreach ($this->applications()->with('reminders')->where('state', ApplicationState::Sent)->get() as $application) {
            $found[] = $this->automatic($application);
        }

        $found = array_values(array_filter($found));
        usort($found, fn (array $a, array $b) => $b['waiting_days'] <=> $a['waiting_days']);

        return $found;
    }

    /**
     * @return Builder<Application>
     */
    private function applications(): Builder
    {
        return Application::query()
            ->select(['id', 'user_id', 'job_title', 'job_company', 'state', 'created_at'])
            ->with('events')
            ->orderBy('id');
    }

    /**
     * The event as first recorded, so correcting its day or its note does not
     * bring back what the person already decided.
     */
    private function original(Application $application, ApplicationEvent $event): ApplicationEvent
    {
        while ($event->kind === ApplicationEventKind::Correction) {
            $event = $application->events->findOrFail($event->corrects_id);
        }

        return $event;
    }

    /**
     * Without the time, so a day with 23 or 25 hours is still one day.
     */
    private function daysSince(CarbonImmutable $moment): int
    {
        return (int) Date::parse($moment->setTimezone(self::TIME_ZONE)->toDateString(), 'UTC')
            ->diffInDays(Date::parse(self::today(), 'UTC'));
    }

    /**
     * @return FollowUp
     */
    private function own(Application $application, ApplicationReminder $reminder): array
    {
        return $this->item(ReminderKind::Own->value, $application, [
            'reminder_id' => $reminder->id,
            'remind_on' => $reminder->remind_on,
            'note' => $reminder->note,
        ]);
    }

    /**
     * @param  array{reminder_id?: int, event_id?: int, remind_on?: string|null, note?: string|null, interview_at?: CarbonImmutable|null, sent_at?: CarbonImmutable, waiting_days?: int}  $details
     * @return FollowUp
     */
    private function item(string $kind, Application $application, array $details): array
    {
        return [
            'kind' => $kind,
            'application' => $this->tracking->summary($application),
            'reminder_id' => null,
            'event_id' => null,
            'remind_on' => null,
            'note' => null,
            'interview_at' => null,
            'sent_at' => null,
            'waiting_days' => null,
            ...$details,
        ];
    }
}
