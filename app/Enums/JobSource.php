<?php

namespace App\Enums;

/**
 * Where a job came from. An external ID is unique within its source.
 */
enum JobSource: string
{
    case Link = 'link';
    case Text = 'text';
    case LinkedIn = 'linkedin';
    case ItJobs = 'itjobs';
    case Greenhouse = 'greenhouse';
    case Lever = 'lever';
    case Ashby = 'ashby';
}
