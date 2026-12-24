<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The helper may not submit what it was about to. The task fails with the
 * reason, which is shown as `helper_tasks.error.<reason>`.
 */
class SubmissionRefused extends RuntimeException
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct("Nothing may be submitted: {$reason}.");
    }

    /** What is in the form is no longer what the person approved. */
    public static function approvalChanged(): self
    {
        return new self('approval_changed');
    }

    /** The form is not the one the person confirmed. */
    public static function formChanged(): self
    {
        return new self('form_changed');
    }

    /** The daily limit was reached, or LinkedIn is paused. */
    public static function limitReached(): self
    {
        return new self('limit_reached');
    }

    /** The kind of task leaves submitting to the person. */
    public static function neverSubmits(): self
    {
        return new self('never_submits');
    }
}
