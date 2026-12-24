<?php

namespace App\Enums;

/**
 * What the statistics count. ApplicationStats decides what is in each one.
 */
enum StatsMeasure: string
{
    case Sent = 'sent';

    /** Any answer of the company, also a rejection. */
    case Replied = 'replied';

    case Interview = 'interview';
    case Offer = 'offer';
    case Rejected = 'rejected';
}
