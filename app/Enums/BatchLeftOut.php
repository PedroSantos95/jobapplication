<?php

namespace App\Enums;

/**
 * Why a job chosen for a batch got no application there.
 */
enum BatchLeftOut: string
{
    /** Closed or expired, in every place it was published. */
    case Closed = 'closed';

    /** There is one already, also for the same job from another source. */
    case HasApplication = 'has_application';
}
