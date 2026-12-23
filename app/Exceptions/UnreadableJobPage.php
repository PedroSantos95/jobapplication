<?php

namespace App\Exceptions;

use Exception;

/**
 * A job page could not be read. The message is shown to the person.
 */
class UnreadableJobPage extends Exception
{
    public static function linkedIn(): self
    {
        return new self(__('jobs.read_linkedin'));
    }

    /** The address is not on the public internet. */
    public static function refused(): self
    {
        return new self(__('jobs.read_refused'));
    }

    public static function failed(): self
    {
        return new self(__('jobs.read_failed'));
    }
}
