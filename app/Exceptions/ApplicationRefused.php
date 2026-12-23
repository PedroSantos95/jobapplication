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

    /** Something is sending it at this moment. */
    public static function sending(): self
    {
        return new self('sending');
    }

    /** The person gave up on it. */
    public static function withdrawn(): self
    {
        return new self('withdrawn');
    }

    /** Its state changed since the person looked at it. */
    public static function changed(): self
    {
        return new self('changed');
    }

    /** Only an approved version may be sent. */
    public static function notApproved(): self
    {
        return new self('not_approved');
    }

    /** The state cannot follow the current one. */
    public static function notAllowed(): self
    {
        return new self('not_allowed');
    }

    /** The app cannot send it to that site now, for example without a session. */
    public static function notSendable(): self
    {
        return new self('not_sendable');
    }

    /** An answer cannot be older than the application. */
    public static function beforeSent(): self
    {
        return new self('before_sent');
    }

    /** The AI is writing another version. */
    public static function beingWritten(): self
    {
        return new self('being_written');
    }
}
