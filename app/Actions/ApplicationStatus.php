<?php

namespace App\Actions;

use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Exceptions\ApplicationRefused;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\FormFill;
use App\Models\LinkedInSubmission;
use Illuminate\Support\Facades\DB;

/**
 * The only place that writes the state of an application, each time with an
 * ApplicationEvent. It does not decide what is allowed: the texts and the
 * approval move it up to `approved`, and TrackApplication does the rest.
 *
 * @phpstan-type EventDetails array{
 *     occurred_at?: \Carbon\CarbonImmutable,
 *     sent_via?: \App\Enums\SentVia|null,
 *     interview_at?: \Carbon\CarbonImmutable|null,
 *     note?: string|null,
 *     corrects_id?: int,
 * }
 */
class ApplicationStatus
{
    public function __construct(private HelperTaskQueue $queue) {}

    /**
     * The first line of the history.
     */
    public function created(Application $application): void
    {
        $this->record($application, ApplicationEventKind::Change, null, $application->state, ApplicationEventSource::User, []);
    }

    /**
     * Move it, unless it is already there.
     *
     * @throws ApplicationRefused when it moved since it was read
     */
    public function move(Application $application, ApplicationState $to, ApplicationEventSource $source = ApplicationEventSource::User): void
    {
        if ($application->state !== $to) {
            $this->write($application, $to, ApplicationEventKind::Change, $source);
        }
    }

    /**
     * Record an event even when the state stays the same, such as a second
     * interview, a correction of a date or a note.
     *
     * @param  EventDetails  $details
     *
     * @throws ApplicationRefused when it moved since it was read
     */
    public function write(
        Application $application,
        ApplicationState $to,
        ApplicationEventKind $kind,
        ApplicationEventSource $source,
        array $details = [],
    ): void {
        DB::transaction(function () use ($application, $to, $kind, $source, $details): void {
            $from = $application->state;

            // Only if it is still as it was read, so of two at once one wins.
            $moved = Application::query()
                ->whereKey($application->id)
                ->where('state', $from)
                ->update(['state' => $to]);

            if ($moved === 0) {
                throw ApplicationRefused::changed();
            }

            $application->forceFill(['state' => $to])->syncOriginalAttribute('state');
            $this->record($application, $kind, $from, $to, $source, $details);

            if ($from === ApplicationState::Approved && $to !== $from) {
                $this->stopFilling($application, $to);
            }
        });
    }

    /**
     * What the helper is about to put in a form is no longer approved, or is
     * being sent another way. The one on LinkedIn may be what is sending it.
     */
    private function stopFilling(Application $application, ApplicationState $to): void
    {
        $filling = [
            FormFill::query()->where('application_id', $application->id)->first(),
            $to === ApplicationState::Sending ? null : LinkedInSubmission::query()->where('application_id', $application->id)->first(),
        ];

        foreach ($filling as $form) {
            if ($form?->task?->canCancel()) {
                $this->queue->cancel($form->task, 'approval_changed');
            }
        }
    }

    /**
     * @param  EventDetails  $details
     */
    private function record(
        Application $application,
        ApplicationEventKind $kind,
        ?ApplicationState $from,
        ApplicationState $to,
        ApplicationEventSource $source,
        array $details,
    ): void {
        ApplicationEvent::create([
            'application_id' => $application->id,
            'kind' => $kind,
            'from_state' => $from,
            'to_state' => $to,
            'source' => $source,
            'occurred_at' => now(),
            'recorded_at' => now(),
            ...$details,
        ]);
        $application->unsetRelation('events');
    }
}
