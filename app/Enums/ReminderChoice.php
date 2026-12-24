<?php

namespace App\Enums;

/**
 * What the person decided about a reminder.
 */
enum ReminderChoice: string
{
    case Done = 'done';
    case Dismissed = 'dismissed';

    /** It comes back on another day, so it is never an outcome. */
    case Postponed = 'postponed';
}
