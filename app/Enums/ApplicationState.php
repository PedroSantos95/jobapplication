<?php

namespace App\Enums;

enum ApplicationState: string
{
    /** Nothing written yet. */
    case Draft = 'draft';

    /** There is a version for the person to check. */
    case InReview = 'in_review';

    case Approved = 'approved';
}
