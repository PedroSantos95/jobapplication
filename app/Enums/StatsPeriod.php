<?php

namespace App\Enums;

/**
 * Which applications the statistics count, by the day they were sent.
 */
enum StatsPeriod: string
{
    case Month = '30';
    case Quarter = '90';
    case All = 'all';

    /** Until the person chooses another. Shorter ones miss late answers. */
    public const self DEFAULT = self::Quarter;

    /** With today. Null for no limit. */
    public function days(): ?int
    {
        return $this === self::All ? null : (int) $this->value;
    }
}
