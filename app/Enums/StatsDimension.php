<?php

namespace App\Enums;

/**
 * What the results can be compared by.
 */
enum StatsDimension: string
{
    /** For an application that has no value to compare. */
    public const string UNKNOWN = 'unknown';

    case Source = 'source';
    case SentVia = 'sent_via';
    case Language = 'language';
    case Fit = 'fit';

    /**
     * The groups, in the order they are shown.
     *
     * @return list<string>
     */
    public function groups(): array
    {
        return [...match ($this) {
            self::Source => array_column(JobSource::cases(), 'value'),
            self::SentVia => array_column(SentVia::cases(), 'value'),
            self::Language => array_column(DraftLanguage::cases(), 'value'),
            // The ranges of FitScore.
            self::Fit => ['high', 'medium', 'low'],
        }, self::UNKNOWN];
    }
}
