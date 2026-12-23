<?php

namespace App\Enums;

enum ApplicationState: string
{
    /** Nothing written yet. */
    case Draft = 'draft';

    /** There is a version for the person to check. */
    case InReview = 'in_review';

    case Approved = 'approved';

    /** Nothing sets it yet. */
    case Sent = 'sent';

    /**
     * Whether the texts may still change. A new state may not, unless it is
     * added here.
     */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::InReview, self::Approved], true);
    }
}
