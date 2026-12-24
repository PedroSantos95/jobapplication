<?php

namespace App\Support;

use App\Enums\FitRecommendation;
use App\Models\FitAssessment;

/**
 * Turns the requirements of an advert into a score and advice. The AI only
 * says how each requirement is answered, so the same answers always give the
 * same score, for any job.
 *
 * The score is the share of the weight of the requirements that the profile
 * covers. What cannot be compared does not count, for or against.
 *
 * @phpstan-import-type Requirement from FitAssessment
 */
class FitScore
{
    private const array WEIGHT = ['required' => 3, 'preferred' => 1];

    private const array COVERED = ['met' => 1.0, 'partial' => 0.5, 'missing' => 0.0];

    /** The statistics use the same ranges, named in `stats.fit.*`. */
    public const int APPLY_FROM = 70;

    public const int MAYBE_FROM = 40;

    /** With fewer requirements a high score says too little to advise on. */
    private const int ENOUGH_REQUIREMENTS = 3;

    /**
     * @param  list<Requirement>  $requirements
     */
    public static function of(array $requirements): ?int
    {
        $total = 0;
        $covered = 0.0;

        foreach (self::compared($requirements) as $requirement) {
            $weight = self::WEIGHT[$requirement['importance']];
            $total += $weight;
            $covered += $weight * self::COVERED[$requirement['status']];
        }

        return $total === 0 ? null : (int) round(100 * $covered / $total);
    }

    /**
     * A conflict limits the advice and leaves the score as it is.
     *
     * @param  list<Requirement>  $requirements
     * @param  list<array{blocking: bool}>  $conflicts
     */
    public static function recommendation(array $requirements, array $conflicts): FitRecommendation
    {
        $score = self::of($requirements);

        return match (true) {
            in_array(true, array_column($conflicts, 'blocking'), true) => FitRecommendation::Skip,
            $score === null => FitRecommendation::Maybe,
            $score < self::MAYBE_FROM => FitRecommendation::Skip,
            $score < self::APPLY_FROM, $conflicts !== [], count(self::compared($requirements)) < self::ENOUGH_REQUIREMENTS => FitRecommendation::Maybe,
            default => FitRecommendation::Apply,
        };
    }

    /**
     * @param  list<Requirement>  $requirements
     * @return list<Requirement>
     */
    private static function compared(array $requirements): array
    {
        return array_values(array_filter($requirements, fn (array $requirement) => isset(self::COVERED[$requirement['status']])));
    }
}
