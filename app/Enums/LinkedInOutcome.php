<?php

namespace App\Enums;

/**
 * How a visit to the application form of a LinkedIn job ended, as in
 * `linkedin_apply/v1/result.json`.
 */
enum LinkedInOutcome: string
{
    /** LinkedIn confirmed it. */
    case Sent = 'sent';

    /** Filled in, and waiting for the person to confirm. */
    case Review = 'review';

    /** There are questions only the person can answer. */
    case Questions = 'questions';

    case JobClosed = 'job_closed';
    case AlreadyApplied = 'already_applied';
    case NoEasyApply = 'no_easy_apply';

    /** The form asks for something the helper cannot fill in. */
    case UnsupportedForm = 'unsupported_form';
}
