<?php

namespace App\Enums;

/**
 * Where a job of a batch stands. Nothing stores it: it comes from the
 * application and its task.
 */
enum BatchItemState: string
{
    /** See BatchLeftOut. */
    case LeftOut = 'left_out';

    /** In the queue, so it can still be cancelled. */
    case Waiting = 'waiting';

    case Writing = 'writing';

    /** Failed, or it needs the person. It can be tried again alone. */
    case Stopped = 'stopped';

    case Cancelled = 'cancelled';

    /** There is a version for the person to decide about. */
    case ToReview = 'to_review';

    /** Also when it was sent since. */
    case Approved = 'approved';

    /** The person gave up on it. */
    case Discarded = 'discarded';
}
