<?php

namespace Tests\Unit;

use App\Enums\FitRecommendation;
use App\Support\FitScore;
use PHPUnit\Framework\TestCase;

class FitScoreTest extends TestCase
{
    public function test_the_score_is_the_covered_share_of_the_weight(): void
    {
        $this->assertSame(100, FitScore::of($this->requirements('met', 'met')));
        $this->assertSame(0, FitScore::of($this->requirements('missing')));
        $this->assertSame(50, FitScore::of($this->requirements('partial')));
        // 3 of 3, 0 of 3 and 1 of 1.
        $this->assertSame(57, FitScore::of([...$this->requirements('met', 'missing'), $this->requirement('met', 'preferred')]));
    }

    public function test_what_cannot_be_compared_does_not_count(): void
    {
        $this->assertSame(100, FitScore::of($this->requirements('met', 'unclear')));
        $this->assertNull(FitScore::of($this->requirements('unclear')));
        $this->assertNull(FitScore::of([]));
    }

    public function test_the_advice_follows_the_score_and_the_conflicts(): void
    {
        $good = $this->requirements('met', 'met', 'met');
        $soft = [['blocking' => false]];
        $hard = [['blocking' => false], ['blocking' => true]];

        foreach ([
            [FitRecommendation::Apply, $good, []],
            [FitRecommendation::Maybe, $good, $soft],
            [FitRecommendation::Skip, $good, $hard],
            [FitRecommendation::Maybe, $this->requirements('met', 'met'), []],
            [FitRecommendation::Maybe, $this->requirements('met', 'partial', 'missing'), []],
            [FitRecommendation::Skip, $this->requirements('met', 'missing', 'missing'), []],
            [FitRecommendation::Skip, $this->requirements('missing'), $soft],
            [FitRecommendation::Maybe, [], []],
            [FitRecommendation::Skip, [], $hard],
        ] as [$expected, $requirements, $conflicts]) {
            $this->assertSame($expected, FitScore::recommendation($requirements, $conflicts));
        }
    }

    /**
     * @return list<array{text: string, quote: string|null, importance: string, status: string, fact_ids: list<string>}>
     */
    private function requirements(string ...$statuses): array
    {
        return array_map(fn (string $status) => $this->requirement($status), array_values($statuses));
    }

    /**
     * @return array{text: string, quote: string|null, importance: string, status: string, fact_ids: list<string>}
     */
    private function requirement(string $status, string $importance = 'required'): array
    {
        return ['text' => 'PHP', 'quote' => 'PHP', 'importance' => $importance, 'status' => $status, 'fact_ids' => []];
    }
}
