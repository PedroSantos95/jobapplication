<?php

namespace App\Actions;

use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Enums\CareerFactKind;
use App\Enums\FormQuestionKind;
use App\Enums\JobSource;
use App\Enums\LinkedInOutcome;
use App\Enums\LinkedInUse;
use App\Enums\SentVia;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\InvalidHelperTaskResult;
use App\Exceptions\SubmissionRefused;
use App\HelperTasks\ApplyOnLinkedIn;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\ApplicationFile;
use App\Models\CareerProfile;
use App\Models\HelperTask;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSubmission;
use App\Models\SavedAnswer;
use App\Support\LinkedInIntegration;
use App\Support\LinkedInLimits;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Sends an approved application through the form LinkedIn has for a job.
 *
 * Each step is a visit of the helper to the form, which it fills in from the
 * start. It ends with questions for the person, with the form for them to
 * confirm, or with the application sent. The helper asks permit() right before
 * the final click, and only a yes there moves the application to `sending`.
 * From then on it is never sent again unless the person says it was not sent.
 */
class SubmitOnLinkedIn
{
    public function __construct(
        private HelperTaskQueue $queue,
        private TrackApplication $tracking,
        private ApplicationApprovals $approvals,
        private ApplicationFiles $files,
        private LinkedInLimits $limits,
        private LinkedInIntegration $integration,
    ) {}

    /** Whether the person can send it this way now. */
    public function isAvailable(Application $application): bool
    {
        return $this->integration->isOn()
            && $this->jobId($application) !== null
            && LinkedInAccount::current()->isConnected()
            && $application->state === ApplicationState::Approved
            && $this->approvals->approvedDraft($application) !== null;
    }

    /**
     * Visit the form. It is submitted only if the person confirmed it, or
     * chose to send without confirming. Nothing happens while a visit goes on.
     *
     * @throws ApplicationRefused
     */
    public function start(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            $submission = $this->idle($application->lockForChange());

            if ($submission !== null) {
                $this->visit($submission);
            }
        });
    }

    /**
     * Take the answers of the person and visit the form again.
     *
     * @param  string  $seen  The visit whose questions they answered
     * @param  array<int, array{values: list<string>, save: bool}>  $answers  By the position of the question
     *
     * @throws ApplicationRefused
     */
    public function answer(Application $application, string $seen, array $answers): void
    {
        DB::transaction(function () use ($application, $seen, $answers): void {
            $submission = $this->idle($application->lockForChange());

            if ($submission?->helper_task_id !== $seen || $submission->outcome !== LinkedInOutcome::Questions) {
                throw ApplicationRefused::changed();
            }

            $given = collect($submission->answers)->keyBy($this->keyOf(...));

            foreach ($submission->questions ?? [] as $index => $question) {
                $kind = FormQuestionKind::from($question['kind']);
                $answer = ['question' => $question['question'], 'kind' => $question['kind'], 'values' => $answers[$index]['values']];
                $given[$this->keyOf($answer)] = $answer;

                if ($answers[$index]['save'] && $kind->canBeSaved() && $answer['values'] !== []) {
                    SavedAnswer::remember($answer['question'], $kind, $answer['values']);
                }
            }

            $submission->forceFill(['answers' => $given->values()->all()]);
            $this->visit($submission);
        });
    }

    /**
     * The person read the form and wants it sent as it is.
     *
     * @param  string  $seen  formHash() of the form they read
     *
     * @throws ApplicationRefused
     */
    public function confirm(Application $application, string $seen): void
    {
        DB::transaction(function () use ($application, $seen): void {
            $submission = $this->idle($application->lockForChange());

            if ($submission?->formHash() !== $seen) {
                throw ApplicationRefused::changed();
            }

            $submission->forceFill(['confirmed_hash' => $seen]);
            $this->visit($submission);
        });
    }

    /**
     * Stop before anything is submitted. The answers stay for the next time,
     * unless the person saw the form with them and did not want it.
     *
     * @throws ApplicationRefused
     */
    public function cancel(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            $submission = $application->lockForChange()->linkedInSubmission;

            if ($submission === null) {
                return;
            }

            if ($submission->task?->canCancel() && ! $this->queue->cancel($submission->task)) {
                throw ApplicationRefused::changed();
            }

            $submission->forceFill([
                'helper_task_id' => null,
                'outcome' => null,
                'questions' => null,
                'answers' => $submission->form === null ? $submission->answers : null,
                'form' => null,
                'confirmed_hash' => null,
            ])->save();
        });
    }

    /**
     * Keep the form as the helper filled it in.
     *
     * @param  array<string, mixed>  $form  Fits `linkedin_apply/v1/part.json`
     */
    public function saveForm(HelperTask $task, array $form): void
    {
        // What was permitted is the record of what was sent.
        if (! $task->mayHaveSubmitted()) {
            $this->submissionOf($task)?->forceFill(['form' => $form])->save();
        }
    }

    /**
     * The last check before the final click, in the transaction that records
     * that something may have been submitted. It takes the application, so that
     * nothing else sends it.
     *
     * @throws SubmissionRefused
     */
    public function permit(HelperTask $task): void
    {
        $submission = $this->submissionOf($task) ?? throw SubmissionRefused::approvalChanged();
        $application = Application::query()->findOrFail($submission->application_id);

        try {
            $draft = $this->tracking->startSending($application, ApplicationEventSource::Helper);
        } catch (ApplicationRefused) {
            throw SubmissionRefused::approvalChanged();
        }

        if ($this->files->forApproved($draft)['cv']->id !== $submission->application_file_id) {
            throw SubmissionRefused::approvalChanged();
        }

        $hash = $submission->formHash();

        if ($hash === null || ($hash !== $submission->confirmed_hash && ! LinkedInAccount::current()->send_without_review)) {
            throw SubmissionRefused::formChanged();
        }

        if (! $this->limits->countNow(LinkedInUse::Application)) {
            throw SubmissionRefused::limitReached();
        }

        $submission->forceFill(['permitted_at' => now()])->save();
    }

    /**
     * @param  array<string, mixed>  $result  Fits `linkedin_apply/v1/result.json`
     *
     * @throws InvalidHelperTaskResult
     */
    public function finish(HelperTask $task, array $result): void
    {
        $outcome = LinkedInOutcome::from($result['outcome']);
        $submission = $this->submissionOf($task);

        // Only what was permitted can be sent, and after that nothing else is certain.
        if (($outcome === LinkedInOutcome::Sent) !== $task->mayHaveSubmitted()
            || ($outcome === LinkedInOutcome::Questions) !== ($result['questions'] !== [])
            || ($outcome === LinkedInOutcome::Review && $submission?->form === null)) {
            throw new InvalidHelperTaskResult('The outcome does not fit what the task did.');
        }

        if ($submission === null) {
            return;
        }

        if ($outcome === LinkedInOutcome::Sent) {
            $this->tracking->finishSending(
                Application::query()->findOrFail($submission->application_id),
                ApplicationEventSource::LinkedIn,
                ['sent_via' => SentVia::LinkedIn],
            );
            $submission->forceFill(['submitted_at' => now()]);
        }

        $submission->forceFill(['outcome' => $outcome, 'questions' => $result['questions']])->save();
    }

    /**
     * What the page of the application shows, or null when it has nothing to
     * do with LinkedIn at this moment.
     *
     * @return array<string, mixed>|null
     */
    public function describe(Application $application): ?array
    {
        $submission = $application->linkedInSubmission;
        $available = $this->isAvailable($application);

        if (! $available && ($submission?->task === null || $application->state !== ApplicationState::Approved || ! $this->integration->isOn())) {
            return null;
        }

        $account = LinkedInAccount::current();
        $task = $submission?->task;

        return [
            'available' => $available,
            'visit' => $task === null ? null : $task->only(['id', 'state', 'error_code']),
            'outcome' => $submission?->outcome,
            'questions' => $submission->questions ?? [],
            'form' => $submission?->form,
            'form_hash' => $submission?->formHash(),
            'limit' => [
                'per_day' => $account->perDay(LinkedInUse::Application),
                'used' => $account->usedToday(LinkedInUse::Application),
            ],
            'send_without_review' => $account->send_without_review,
        ];
    }

    /**
     * The submission of an application that can be sent this way, ready for
     * another visit. Null while one goes on.
     *
     * @throws ApplicationRefused
     */
    private function idle(Application $application): ?LinkedInSubmission
    {
        if (! $this->isAvailable($application)) {
            throw $application->state === ApplicationState::Approved ? ApplicationRefused::notSendable() : ApplicationRefused::notApproved();
        }

        $submission = $application->linkedInSubmission ?? (new LinkedInSubmission)->forceFill(['application_id' => $application->id]);

        return $submission->isWorking() ? null : $submission;
    }

    private function visit(LinkedInSubmission $submission): void
    {
        // One that waits for the person is replaced by this one.
        if ($submission->task?->canCancel()) {
            $this->queue->cancel($submission->task);
        }

        $application = Application::query()->findOrFail($submission->application_id);
        $draft = $this->approvals->approvedDraft($application) ?? throw ApplicationRefused::notApproved();
        $files = $this->files->forApproved($draft);
        $task = $this->queue->add(ApplyOnLinkedIn::NAME, [
            'job_id' => $this->jobId($application),
            // permit() checks it again, with the form as it is then.
            'submit' => $submission->confirmed_hash !== null || LinkedInAccount::current()->send_without_review,
            'files' => array_map(fn (ApplicationFile $file) => ['name' => $file->name, 'content' => $file->body], $files),
            ...$this->facts($draft),
            'answers' => $submission->answers ?? [],
            'saved_answers' => SavedAnswer::query()->get()
                ->map(fn (SavedAnswer $answer) => $answer->only(['question', 'kind', 'values']))->all(),
        ]);

        $submission->forceFill([
            'application_file_id' => $files['cv']->id,
            'helper_task_id' => $task->id,
            'outcome' => null,
            'questions' => null,
            'form' => null,
        ])->save();
    }

    /**
     * What may be written in a form without asking. The contacts are those of
     * the approved CV, and the rest is confirmed in the profile.
     *
     * @return array<string, mixed>
     */
    private function facts(ApplicationDraft $draft): array
    {
        $profile = CareerProfile::current()->confirmedData();
        $only = fn (?array $from, array $fields) => array_map(fn (string $field) => $from[$field] ?? null, array_combine($fields, $fields));

        return [
            'contact' => $only($draft->content['cv']['contact'], ['name', 'email', 'phone', 'location']),
            'links' => array_map(fn (array $link) => Arr::only($link, ['label', 'url']), $profile['links']),
            CareerFactKind::Preferences->value => $only($profile['preferences'], ['salary_amount', 'salary_period', 'notice_period_days', 'right_to_work_eu']),
        ];
    }

    /** The number of a LinkedIn job with a form of its own, or null. */
    private function jobId(Application $application): ?string
    {
        $job = $application->jobPosting;

        return $job?->source === JobSource::LinkedIn
            && $job->easy_apply === true
            && preg_match('/^[1-9]\d{0,19}$/D', (string) $job->external_id) === 1 ? $job->external_id : null;
    }

    /** Null when the person cancelled it, or there was another visit since. */
    private function submissionOf(HelperTask $task): ?LinkedInSubmission
    {
        return LinkedInSubmission::query()->where('helper_task_id', $task->id)->first();
    }

    /**
     * @param  array{question: string, kind: string}  $answer
     */
    private function keyOf(array $answer): string
    {
        return SavedAnswer::key($answer['question'], FormQuestionKind::from($answer['kind']));
    }
}
