<?php

namespace App\Support;

use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Models\JobPosting;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Locale;

/**
 * Compares the filled-in fields of a job with the preferences of the person,
 * without AI. Only what is certain is a conflict. What the job does not say
 * is something to confirm.
 *
 * A blocking conflict is about something the person ruled out.
 *
 * @phpstan-type Conflict array{code: 'place_excluded'|'work_mode'|'salary', blocking: bool}
 * @phpstan-type Rules array{conflicts: list<Conflict>, confirm: list<string>}
 */
class FitRules
{
    /** How much presence each arrangement asks for. */
    private const array PRESENCE = ['remote' => 0, 'hybrid' => 1, 'on_site' => 2];

    /** The most payments a year for one monthly salary in Portugal. */
    private const int PAYMENTS = 14;

    /**
     * @param  array<string, mixed>|null  $preferences  As in CareerProfile::confirmedData()
     * @return Rules
     */
    public static function check(JobPosting $job, ?array $preferences): array
    {
        $preferences ??= [];
        $conflicts = [];
        $confirm = [];

        foreach ([self::workMode($job, $preferences), self::place($job, $preferences), self::salary($job, $preferences)] as $found) {
            if (is_array($found)) {
                $conflicts[] = $found;
            } elseif ($found !== null) {
                $confirm[] = $found;
            }
        }

        // The ones that rule a job out first.
        usort($conflicts, fn (array $a, array $b) => $b['blocking'] <=> $a['blocking']);

        return ['conflicts' => $conflicts, 'confirm' => $confirm];
    }

    /**
     * @param  array<string, mixed>  $preferences
     * @return Conflict|string|null
     */
    private static function workMode(JobPosting $job, array $preferences): array|string|null
    {
        if ($job->work_mode === null) {
            return 'work_mode_unknown';
        }

        $wanted = self::PRESENCE[$preferences['work_arrangement'] ?? 'any'] ?? null;
        $offered = self::PRESENCE[$job->work_mode->value];

        return match (true) {
            $wanted === null || $offered === $wanted => null,
            $offered > $wanted => ['code' => 'work_mode', 'blocking' => $offered - $wanted === 2],
            // Less presence than wanted is rarely a problem.
            default => 'work_mode_differs',
        };
    }

    /**
     * @param  array<string, mixed>  $preferences
     * @return Conflict|string|null
     */
    private static function place(JobPosting $job, array $preferences): array|string|null
    {
        if ($job->work_mode === WorkMode::Remote) {
            return null;
        }

        $places = self::places($job);

        if ($places === []) {
            return 'place_unknown';
        }

        $excluded = self::names($preferences['excluded_locations'] ?? null);
        $wanted = self::names($preferences['locations'] ?? null);
        $ruledOut = array_filter($places, fn (array $names) => array_intersect($names, $excluded) !== []);

        if ($ruledOut !== []) {
            // One of several places may still do, and it may turn out to be remote.
            return count($ruledOut) === count($places) && $job->work_mode !== null
                ? ['code' => 'place_excluded', 'blocking' => true]
                : 'place_may_be_excluded';
        }

        return $wanted === [] || array_intersect(Arr::flatten($places), $wanted) !== [] ? null : 'place_not_listed';
    }

    /**
     * Only a job whose best salary is lower in any reading is a conflict.
     *
     * @param  array<string, mixed>  $preferences
     * @return Conflict|string|null
     */
    private static function salary(JobPosting $job, array $preferences): array|string|null
    {
        if ($job->salary_min === null && $job->salary_max === null) {
            return 'salary_unknown';
        }

        $wanted = $preferences['salary_amount'] ?? null;

        if ($wanted === null) {
            return null;
        }

        // Without a maximum the job may pay more than it says.
        if ($job->salary_max === null) {
            return (float) $job->salary_min >= $wanted && $job->salary_currency === 'EUR' && $job->salary_period?->value === $preferences['salary_period']
                ? null
                : 'salary_unclear';
        }

        $best = (float) $job->salary_max;
        $factor = match ([$job->salary_period, $preferences['salary_period']]) {
            [SalaryPeriod::Year, 'year'], [SalaryPeriod::Month, 'month'] => 1,
            [SalaryPeriod::Month, 'year'] => self::PAYMENTS,
            [SalaryPeriod::Year, 'month'] => 1 / 12,
            default => null,
        };

        return match (true) {
            $job->salary_currency !== 'EUR' || $factor === null => 'salary_unclear',
            round($best * $factor, 2) < $wanted => ['code' => 'salary', 'blocking' => false],
            default => null,
        };
    }

    /**
     * The places a job names. Each is a list of names, from the town to the
     * country, because "Porto, Portugal" is in both.
     *
     * @return list<list<string>>
     */
    private static function places(JobPosting $job): array
    {
        $country = $job->country === null ? [] : array_filter([
            $job->country,
            class_exists(Locale::class) ? Locale::getDisplayRegion("-{$job->country}", 'pt_PT') : null,
            class_exists(Locale::class) ? Locale::getDisplayRegion("-{$job->country}", 'en') : null,
        ]);
        $places = preg_split('~[/;|]|\s(?:ou|or)\s~iu', (string) $job->location, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $places = $places === [] ? [''] : $places;

        return array_values(array_filter(array_map(
            fn (string $place) => self::names([...(preg_split('~[,()]|\s[-–]\s~u', $place) ?: []), ...$country]),
            $places,
        )));
    }

    /**
     * Without accents or case, so "Évora" and "evora" are the same.
     *
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $name) => Str::of((string) $name)->ascii()->lower()->squish()->value(),
            is_array($names) ? $names : [],
        )));
    }
}
