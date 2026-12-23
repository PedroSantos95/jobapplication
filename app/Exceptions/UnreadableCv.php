<?php

namespace App\Exceptions;

use Exception;

/**
 * No text could be taken from an uploaded CV. The reason has a message for
 * the person in `career_import.unreadable.<reason>`.
 */
class UnreadableCv extends Exception
{
    /**
     * @param  'type'|'damaged'|'protected'|'image'|'too_many_pages'|'too_long'|'too_complex'  $reason
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The CV cannot be read: {$reason}.");
    }
}
