<?php

namespace App\Enums;

/**
 * What became of a job that an import found.
 */
enum ImportOutcome: string
{
    case Created = 'created';

    /** The person already had it. */
    case Updated = 'updated';

    /** Its page is gone, or did not have what a job needs. */
    case Skipped = 'skipped';
}
