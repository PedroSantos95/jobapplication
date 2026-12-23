<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A change or an approval that no longer fits the application. The reason is
 * shown as `applications.refused.<reason>`.
 */
class ApplicationRefused extends RuntimeException
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct("The application refused it: {$reason}.");
    }

    /** There is a newer version than the one the person was looking at. */
    public static function newerVersion(): self
    {
        return new self('newer_version');
    }

    /** It was sent, so what was sent stays as it is. */
    public static function sent(): self
    {
        return new self('sent');
    }

    /** The AI is writing another version. */
    public static function beingWritten(): self
    {
        return new self('being_written');
    }
}
