<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Nothing was sent, for certain. The reason is shown as `gmail.error.<reason>`.
 */
class GmailFailed extends RuntimeException
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct("Gmail did not send it: {$reason}.");
    }

    public static function notConnected(): self
    {
        return new self('not_connected');
    }

    /** The person or Google removed the permission, or it expired. */
    public static function accessLost(): self
    {
        return new self('access_lost');
    }

    /** The limit of this app. */
    public static function dailyLimit(): self
    {
        return new self('daily_limit');
    }

    /** The limit of Google. */
    public static function googleLimit(): self
    {
        return new self('google_limit');
    }

    /** Google did not accept the message, for example because of the address. */
    public static function rejected(): self
    {
        return new self('rejected');
    }

    /** The Google project of this installation is not ready for Gmail. */
    public static function notSetUp(): self
    {
        return new self('not_set_up');
    }

    public static function unreachable(): self
    {
        return new self('unreachable');
    }
}
