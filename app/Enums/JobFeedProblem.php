<?php

namespace App\Enums;

/**
 * Why a run did not read everything a source has.
 */
enum JobFeedProblem: string
{
    /** No answer, too slow, or an error at the source. */
    case Unreachable = 'unreachable';

    /** Most likely the key is wrong. */
    case Refused = 'refused';

    /** The page of the company does not exist, or no longer does. */
    case NotFound = 'not_found';

    case RateLimited = 'rate_limited';

    /** The answer is not what the documentation describes. */
    case Unreadable = 'unreadable';

    /** The list changed between two pages, so a job may have been missed. */
    case Changed = 'changed';

    /** A source that always has jobs says it has none. */
    case Empty = 'empty';

    /** An error in the app itself. */
    case Unexpected = 'unexpected';
}
