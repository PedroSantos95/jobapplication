<?php

namespace App\Actions;

use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\SentVia;
use App\Exceptions\ApplicationRefused;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\ApplicationEvent;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * What happens to an application from the moment it can be sent: sending it,
 * the answers, giving up, and correcting any of these. Whatever records one
 * of them comes here, with its own source.
 *
 * `$seen` is the last event the person or the program knew about, without
 * counting notes. When there is a newer one nothing changes.
 *
 * @phpstan-import-type EventDetails from ApplicationStatus
 */
class TrackApplication
{
    public function __construct(
        private ApplicationStatus $status,
        private ApplicationApprovals $approvals,
        private HelperTaskQueue $queue,
    ) {}

    /**
     * @param  EventDetails  $details
     *
     * @throws ApplicationRefused
     */
    public function change(
        Application $application,
        ApplicationState $to,
        ?int $seen,
        array $details = [],
        ApplicationEventSource $source = ApplicationEventSource::User,
    ): void {
        $this->locked($application, $seen, function (Application $application) use ($to, $details, $source): void {
            if (! in_array($to, $this->next($application), true)) {
                throw $to === ApplicationState::Sent && $application->state->isEditable()
                    ? ApplicationRefused::notApproved()
                    : ApplicationRefused::notAllowed();
            }

            $this->check($application, $to, $details, $application->standingEvents());

            // Nobody will read what the AI is writing.
            if ($to === ApplicationState::Withdrawn && $application->isBeingWritten() && $application->helperTask !== null) {
                $this->queue->cancel($application->helperTask);
            }

            $this->status->write($application, $to, ApplicationEventKind::Change, $source, $details);
        });
    }

    /**
     * The last change was wrong: another state, or the same with other
     * details. With no state it never happened, and the application goes back
     * to where it was. The wrong event stays in the history.
     *
     * @param  EventDetails  $details
     *
     * @throws ApplicationRefused
     */
    public function correct(Application $application, ?ApplicationState $to, ?int $seen, array $details = []): void
    {
        $this->locked($application, $seen, function (Application $application) use ($to, $details): void {
            $correction = $this->correction($application) ?? throw ApplicationRefused::notAllowed();
            $details['corrects_id'] = $correction['event']->id;

            if ($to === null) {
                $this->status->write($application, $correction['back_to'], ApplicationEventKind::Undo, ApplicationEventSource::User, $details);

                return;
            }

            if (! in_array($to, $correction['states'], true)) {
                throw ApplicationRefused::notAllowed();
            }

            $this->check($application, $to, $details, array_slice($application->standingEvents(), 0, -1));
            $this->status->write($application, $to, ApplicationEventKind::Correction, ApplicationEventSource::User, $details);
        });
    }

    public function note(Application $application, string $note): void
    {
        $application = Application::query()->findOrFail($application->id);
        $this->status->write($application, $application->state, ApplicationEventKind::Note, ApplicationEventSource::User, ['note' => $note]);
    }

    /**
     * Take the application to send it, so nothing else sends it meanwhile.
     * Send exactly the version this returns, then record `sent` with
     * finishSending(), or give it back with stopSending() when it is certain
     * that nothing was sent.
     *
     * @throws ApplicationRefused
     */
    public function startSending(Application $application, ApplicationEventSource $source): ApplicationDraft
    {
        return DB::transaction(function () use ($application, $source): ApplicationDraft {
            $application = $application->lockForChange();
            $draft = $this->approvals->approvedDraft($application) ?? throw ApplicationRefused::notApproved();
            $this->status->move($application, ApplicationState::Sending, $source);

            return $draft;
        });
    }

    /**
     * @param  EventDetails  $details
     *
     * @throws ApplicationRefused
     */
    public function finishSending(Application $application, ApplicationEventSource $source, array $details): void
    {
        $this->status->write($this->beingSent($application), ApplicationState::Sent, ApplicationEventKind::Change, $source, $details);
    }

    /**
     * @throws ApplicationRefused
     */
    public function stopSending(Application $application, ApplicationEventSource $source): void
    {
        $this->status->move($this->beingSent($application), ApplicationState::Approved, $source);
    }

    /**
     * The app could not tell whether the form of a site was sent, so the person
     * checked. Only a no lets it be sent again. Nothing else that sends is
     * settled here.
     *
     * @throws ApplicationRefused
     */
    public function settleSending(Application $application, bool $sent): void
    {
        DB::transaction(function () use ($application, $sent): void {
            $application = Application::query()->lockForUpdate()->findOrFail($application->id);
            $submission = $application->linkedInSubmission;

            if ($submission?->isUnsettled() !== true) {
                throw ApplicationRefused::notAllowed();
            }

            if ($submission->isWorking()) {
                throw ApplicationRefused::sending();
            }

            if ($sent) {
                $this->finishSending($application, ApplicationEventSource::User, [
                    'occurred_at' => $submission->permitted_at,
                    'sent_via' => SentVia::LinkedIn,
                ]);
                $submission->forceFill(['submitted_at' => $submission->permitted_at])->save();
            } else {
                $this->stopSending($application, ApplicationEventSource::User);
                $submission->forceFill(['permitted_at' => null, 'confirmed_hash' => null, 'outcome' => null, 'form' => null])->save();
            }

            // Nothing else waits for the person there.
            if ($submission->task?->canCancel()) {
                $this->queue->cancel($submission->task);
            }

            if (! $sent) {
                $submission->forceFill(['helper_task_id' => null])->save();
            }
        });
    }

    /**
     * What a list shows of an application, and what the dialog that changes
     * its state needs.
     *
     * @return array<string, mixed>
     */
    public function summary(Application $application): array
    {
        $current = collect($application->standingEvents())->last();

        return [
            ...$application->only(['id', 'job_title', 'job_company', 'state', 'created_at']),
            'since' => $current?->occurred_at,
            'interview_at' => $current?->interview_at,
            'next_states' => $this->next($application),
            'last_change' => $application->lastChangeId(),
        ];
    }

    /**
     * What may be recorded next.
     *
     * @return list<ApplicationState>
     */
    public function next(Application $application): array
    {
        return $application->state->next($this->sentEvent($application->standingEvents()) !== null);
    }

    /**
     * What can be corrected: only the last change, so go back one by one.
     * What the app itself sent did happen, and undoing it would let it be
     * sent twice.
     *
     * @return array{event: ApplicationEvent, back_to: ApplicationState, states: list<ApplicationState>}|null
     */
    public function correction(Application $application): ?array
    {
        $events = $application->standingEvents();
        $last = array_pop($events);
        $before = $events === [] ? null : $events[count($events) - 1]->to_state;

        if ($last === null || $before === null) {
            return null;
        }

        $states = $before->next($this->sentEvent($events) !== null);

        return in_array($last->to_state, $states, true)
            ? ['event' => $last, 'back_to' => $before, 'states' => $states]
            : null;
    }

    /**
     * @param  Closure(Application): void  $change
     */
    private function locked(Application $application, ?int $seen, Closure $change): void
    {
        DB::transaction(function () use ($application, $seen, $change): void {
            $application = Application::query()->lockForUpdate()->findOrFail($application->id);

            if ($application->lastChangeId() !== $seen) {
                throw ApplicationRefused::changed();
            }

            $change($application);
        });
    }

    /**
     * @param  EventDetails  $details
     * @param  list<ApplicationEvent>  $before
     */
    private function check(Application $application, ApplicationState $to, array $details, array $before): void
    {
        if ($to === ApplicationState::Sent) {
            if ($this->approvals->approvedDraft($application) === null) {
                throw ApplicationRefused::notApproved();
            }

            return;
        }

        $day = fn (ApplicationEvent $event) => $event->occurred_at->setTimezone('Europe/Lisbon')->toDateString();
        $sent = $this->sentEvent($before);
        $occurredAt = $details['occurred_at'] ?? now()->toImmutable();

        // Days, because a past one has no time.
        if ($sent !== null && $occurredAt->setTimezone('Europe/Lisbon')->toDateString() < $day($sent)) {
            throw ApplicationRefused::beforeSent();
        }
    }

    /**
     * @param  list<ApplicationEvent>  $events
     */
    private function sentEvent(array $events): ?ApplicationEvent
    {
        return array_find($events, fn (ApplicationEvent $event) => $event->to_state === ApplicationState::Sent);
    }

    private function beingSent(Application $application): Application
    {
        $application = Application::query()->findOrFail($application->id);

        return $application->state === ApplicationState::Sending ? $application : throw ApplicationRefused::notAllowed();
    }
}
