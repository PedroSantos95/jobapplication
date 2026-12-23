<?php

namespace App\Enums;

/**
 * What the daily limits count.
 */
enum LinkedInUse: string
{
    case Search = 'search';
    case Application = 'application';

    public function maxPerDay(): int
    {
        return (int) config("linkedin.max_per_day.{$this->value}");
    }
}
