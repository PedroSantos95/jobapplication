<?php

namespace App\Actions;

use App\Enums\ReminderChoice;
use App\Enums\ReminderKind;
use App\Models\Application;
use App\Models\ApplicationReminder;
use App\Support\FollowUps;
use Illuminate\Support\Facades\DB;

/**
 * The only place that writes reminders: those of the person, and what they
 * decide about the automatic ones. It never changes the application.
 */
class DecideReminder
{
    public function __construct(private FollowUps $followUps) {}

    public function add(Application $application, string $day, string $note): void
    {
        ApplicationReminder::create([
            'application_id' => $application->id, 'kind' => ReminderKind::Own, 'remind_on' => $day, 'note' => $note,
        ]);
    }

    /**
     * @param  string|null  $day  Only to postpone
     * @return bool False when it is no longer open, for example in an old page
     */
    public function own(ApplicationReminder $reminder, ReminderChoice $choice, ?string $day = null): bool
    {
        return DB::transaction(function () use ($reminder, $choice, $day): bool {
            $reminder = ApplicationReminder::query()->lockForUpdate()->findOrFail($reminder->id);

            if ($reminder->kind !== ReminderKind::Own || $reminder->outcome !== null) {
                return false;
            }

            return $reminder->update($this->decision($choice, $day ?? $reminder->remind_on));
        });
    }

    /**
     * @param  int  $eventId  The sending it is about, as the person saw it
     * @param  string|null  $day  Only to postpone
     * @return bool False when that reminder is not there any more
     */
    public function automatic(Application $application, ReminderKind $kind, int $eventId, ReminderChoice $choice, ?string $day = null): bool
    {
        return DB::transaction(function () use ($application, $kind, $eventId, $choice, $day): bool {
            $application = Application::query()->lockForUpdate()->findOrFail($application->id);
            $current = $this->followUps->automatic($application);

            if ($current === null || $current['kind'] !== $kind->value || $current['event_id'] !== $eventId) {
                return false;
            }

            ApplicationReminder::query()->updateOrCreate(
                ['application_id' => $application->id, 'kind' => $kind, 'event_id' => $eventId],
                $this->decision($choice, $day),
            );

            return true;
        });
    }

    /**
     * @return array{remind_on: string|null, outcome: ReminderChoice|null, decided_at: mixed}
     */
    private function decision(ReminderChoice $choice, ?string $day): array
    {
        return [
            'remind_on' => $day,
            'outcome' => $choice === ReminderChoice::Postponed ? null : $choice,
            'decided_at' => now(),
        ];
    }
}
