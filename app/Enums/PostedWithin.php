<?php

namespace App\Enums;

/**
 * How old the jobs of a search may be.
 */
enum PostedWithin: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
}
