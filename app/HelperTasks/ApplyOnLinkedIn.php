<?php

namespace App\HelperTasks;

use App\Actions\SubmitOnLinkedIn;
use App\Enums\LinkedInUse;
use App\Models\HelperTask;

/**
 * Fills in the application form of a LinkedIn job, with the person's session,
 * and submits it when it may. SubmitOnLinkedIn decides everything.
 */
class ApplyOnLinkedIn extends LinkedInTask
{
    public const string NAME = 'linkedin_apply';

    public function name(): string
    {
        return self::NAME;
    }

    public function countsAs(): LinkedInUse
    {
        return LinkedInUse::Application;
    }

    /** Most visits only fill in the form, so what counts is submitting it. */
    public function countsWhenStarted(): bool
    {
        return false;
    }

    /** It starts again from the application, with what is approved then. */
    public function canBeRepeated(): bool
    {
        return false;
    }

    public function beforeSubmission(HelperTask $task): void
    {
        app(SubmitOnLinkedIn::class)->permit($task);
    }

    public function applyPart(HelperTask $task, array $part): void
    {
        app(SubmitOnLinkedIn::class)->saveForm($task, $part);
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        app(SubmitOnLinkedIn::class)->finish($task, $result);
    }
}
