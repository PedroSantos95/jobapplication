<?php

namespace App\Support;

use App\Enums\WorkMode;
use App\Models\JobPosting;

/**
 * Whether two adverts are the same job. When in doubt they are not: seeing a
 * job twice is better than missing one.
 */
class SameJob
{
    /** How much of the text two adverts must share. */
    private const float LIKENESS = 0.8;

    /** Shorter texts say too little to compare. */
    private const int MIN_WORDS = 20;

    private const string COMPANY_FORMS = '/\b(unipessoal|lda|limitada|s\.?a\.?|ltda?|limited|inc|llc|gmbh|b\.?v\.?|s\.?l\.?|plc)(?=\W|$)\.?/u';

    /** As in "(m/f/d)". */
    private const string GENDERS = '~[(\[]\s*[mfhwdxn](\s*[/|]\s*[mfhwdxn])+\s*[)\]]|\b[mfhwdxn](/[mfhwdxn])+\b~u';

    /**
     * The same for adverts of the same company with the same title. Null when
     * nothing is left to compare.
     */
    public static function key(string $company, string $title): ?string
    {
        $company = implode(' ', SearchText::words((string) preg_replace(self::COMPANY_FORMS, ' ', SearchText::fold($company))));
        $title = implode(' ', SearchText::words((string) preg_replace(self::GENDERS, ' ', SearchText::fold($title))));

        return $company === '' || $title === '' ? null : hash('xxh128', "{$company}|{$title}");
    }

    /**
     * For two jobs with the same key.
     */
    public static function matches(JobPosting $one, JobPosting $other): bool
    {
        return self::samePlace($one, $other) && self::likeness($one->description, $other->description) >= self::LIKENESS;
    }

    private static function samePlace(JobPosting $one, JobPosting $other): bool
    {
        if ($one->work_mode === WorkMode::Remote && $other->work_mode === WorkMode::Remote) {
            return true;
        }

        return array_intersect(
            PlaceNames::towns($one->location, $one->country),
            PlaceNames::towns($other->location, $other->country),
        ) !== [];
    }

    /**
     * From 0 to 1: the part of all groups of three words that is in both.
     */
    public static function likeness(string $one, string $other): float
    {
        [$one, $other] = [self::shingles($one), self::shingles($other)];

        if ($one === [] || $other === []) {
            return 0;
        }

        $shared = count(array_intersect_key($one, $other));

        return $shared / (count($one) + count($other) - $shared);
    }

    /**
     * @return array<string, true>
     */
    private static function shingles(string $text): array
    {
        $words = SearchText::words($text);
        $shingles = [];

        if (count($words) >= self::MIN_WORDS) {
            for ($i = 0; $i < count($words) - 2; $i++) {
                $shingles["{$words[$i]} {$words[$i + 1]} {$words[$i + 2]}"] = true;
            }
        }

        return $shingles;
    }
}
