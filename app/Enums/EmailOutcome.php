<?php

namespace App\Enums;

enum EmailOutcome: string
{
    /** Handed to Gmail, without an answer yet. */
    case Sending = 'sending';

    case Sent = 'sent';

    /** It is certain that nothing left. */
    case NotSent = 'not_sent';

    /** Gmail did not say. Only the person can find out, in their Sent folder. */
    case Unknown = 'unknown';
}
