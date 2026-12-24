<?php

namespace App\Actions;

use App\Enums\ApplicationState;
use App\Exceptions\ApplicationRefused;
use App\HelperTasks\FillForm;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationFile;
use App\Models\FormFill;
use App\Models\HelperTask;
use App\Models\SavedAnswer;
use App\Support\FormFacts;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Has the helper fill in the form of a company with an approved application.
 * It never submits and never changes the state of the application: the person
 * does the first, and says so for the second.
 */
class FillApplicationForm
{
    public function __construct(
        private HelperTaskQueue $queue,
        private ApplicationApprovals $approvals,
        private ApplicationFiles $files,
    ) {}

    /**
     * Whether the application is approved and has a form that may be opened.
     * LinkedIn is only for SubmitOnLinkedIn.
     */
    public function isAvailable(Application $application): bool
    {
        return $application->state === ApplicationState::Approved
            && $application->formLink()?->isLinkedIn() === false
            && $this->approvals->approvedDraft($application) !== null;
    }

    /**
     * Fill in the form from the start. Nothing happens while the helper has
     * it, or will.
     *
     * @throws ApplicationRefused
     */
    public function start(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            $application = $application->lockForChange();
            $draft = $this->approvals->approvedDraft($application);
            $link = $application->formLink();

            if ($application->state !== ApplicationState::Approved || $draft === null) {
                throw ApplicationRefused::notApproved();
            }

            if ($link === null || $link->isLinkedIn()) {
                throw ApplicationRefused::notSendable();
            }

            $fill = $application->formFill ?? (new FormFill)->forceFill(['application_id' => $application->id]);

            if ($fill->task?->state->isActive()) {
                return;
            }

            $this->drop($fill);
            $task = $this->queue->add(FillForm::NAME, [
                'url' => $link->url(),
                'files' => array_map(fn (ApplicationFile $file) => ['name' => $file->name, 'content' => $file->body], $this->files->forApproved($draft)),
                // Pay, notice and the right to work are for the person to write.
                ...Arr::only(FormFacts::of($draft), ['contact', 'links']),
                'saved_answers' => SavedAnswer::query()->get()
                    ->map(fn (SavedAnswer $answer) => $answer->only(['question', 'kind', 'values']))->all(),
            ]);

            $fill->forceFill(['application_draft_id' => $draft->id, 'helper_task_id' => $task->id, 'result' => null])->save();
        });
    }

    /**
     * Stop, and forget how the last one ended.
     *
     * @throws ApplicationRefused
     */
    public function cancel(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            $fill = $application->lockForChange()->formFill;

            if ($fill !== null) {
                $this->drop($fill);
                $fill->forceFill(['helper_task_id' => null, 'result' => null])->save();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $result  Fits `fill_form/v1/result.json`
     */
    public function finish(HelperTask $task, array $result): void
    {
        FormFill::query()->where('helper_task_id', $task->id)->first()?->forceFill(['result' => $result])->save();
    }

    /**
     * What the page of the application shows, or null when there is no form
     * to fill in now.
     *
     * @return array{task: array<string, mixed>|null, result: array<string, mixed>|null}|null
     */
    public function describe(Application $application): ?array
    {
        if (! $this->isAvailable($application)) {
            return null;
        }

        $fill = $application->formFill;

        // What went in the form was another version.
        if ($fill?->application_draft_id !== $this->approvals->approvedDraft($application)?->id) {
            $fill = null;
        }

        return ['task' => $fill?->task?->only(['id', 'state', 'error_code']), 'result' => $fill?->result];
    }

    /**
     * @throws ApplicationRefused
     */
    private function drop(FormFill $fill): void
    {
        if ($fill->task?->canCancel() && ! $this->queue->cancel($fill->task)) {
            throw ApplicationRefused::changed();
        }
    }
}
