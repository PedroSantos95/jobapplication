<?php

namespace App\Support;

use App\Enums\DraftLanguage;
use App\Models\JobPosting;

/**
 * Suggests the language of an application. The words of the advert count more
 * than what its page declares, which is often the language of the site.
 */
class AdvertLanguage
{
    private const array COMMON_WORDS = [
        'pt' => ['de', 'da', 'do', 'das', 'dos', 'e', 'em', 'para', 'com', 'uma', 'um', 'que', 'não', 'na', 'no', 'os', 'ou', 'ao', 'à', 'por', 'será', 'são', 'nos'],
        'en' => ['the', 'and', 'of', 'to', 'in', 'for', 'with', 'you', 'we', 'our', 'your', 'are', 'is', 'will', 'on', 'be', 'or', 'from', 'this', 'that', 'have'],
    ];

    public static function of(JobPosting $job): DraftLanguage
    {
        return self::ofText($job->description) ?? match ($job->language) {
            null, 'pt' => DraftLanguage::Portuguese,
            default => DraftLanguage::English,
        };
    }

    /**
     * Null when the text is too short or mixed to tell.
     */
    public static function ofText(string $text): ?DraftLanguage
    {
        $words = array_count_values(preg_split('/[^\p{L}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: []);
        $count = fn (string $language): int => array_sum(array_intersect_key($words, array_flip(self::COMMON_WORDS[$language])));
        $portuguese = $count('pt');
        $english = $count('en');

        return match (true) {
            max($portuguese, $english) < 3 => null,
            $portuguese >= 2 * $english => DraftLanguage::Portuguese,
            $english >= 2 * $portuguese => DraftLanguage::English,
            default => null,
        };
    }
}
