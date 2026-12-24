<?php

namespace App\Enums;

enum ReminderKind: string
{
    /** Written by the person, with a day and a note. */
    case Own = 'own';

    /** Worked out by FollowUps: some days without an answer. */
    case FollowUp = 'follow_up';

    /** Worked out by FollowUps: so many days that it may as well be closed. */
    case Close = 'close';
}
