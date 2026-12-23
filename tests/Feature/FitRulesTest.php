<?php

namespace Tests\Feature;

use App\Models\JobPosting;
use App\Support\FitRules;
use Tests\TestCase;

class FitRulesTest extends TestCase
{
    private const array SALARY = ['salary_max' => 90000, 'salary_currency' => 'EUR', 'salary_period' => 'year'];

    public function test_work_in_an_excluded_place_is_a_conflict(): void
    {
        foreach ([
            [['Évora'], 'evora, Portugal', null],
            [['Portugal'], 'Porto, Portugal', null],
            [['Portugal'], 'Porto', 'PT'],
            [['Espanha'], null, 'ES'],
            [['Porto', 'Braga'], 'Porto ou Braga', null],
        ] as [$excluded, $location, $country]) {
            foreach (['on_site', 'hybrid'] as $mode) {
                $this->assertRules(['place_excluded'], [], ['location' => $location, 'country' => $country, 'work_mode' => $mode], ['excluded_locations' => $excluded]);
            }
        }
    }

    public function test_only_a_certain_place_is_a_conflict(): void
    {
        $excluded = ['excluded_locations' => ['Porto']];

        $this->assertRules([], [], ['location' => 'Porto', 'work_mode' => 'remote'], $excluded);
        $this->assertRules([], ['place_may_be_excluded'], ['location' => 'Porto / Lisboa'], $excluded);
        $this->assertRules([], ['work_mode_unknown', 'place_may_be_excluded'], ['location' => 'Porto', 'work_mode' => null], $excluded);
        // Other places that only share a word.
        $this->assertRules([], [], ['location' => 'Porto Santo'], $excluded);
        $this->assertRules([], ['place_not_listed'], ['location' => 'Faro'], ['locations' => ['Lisboa']]);
        $this->assertRules([], [], ['location' => 'Lisboa, Portugal'], ['locations' => ['lisboa']]);
    }

    public function test_more_presence_than_wanted_is_a_conflict(): void
    {
        foreach ([
            ['remote', 'on_site', ['work_mode'], [], true],
            ['remote', 'hybrid', ['work_mode'], [], false],
            ['hybrid', 'on_site', ['work_mode'], [], false],
            ['hybrid', 'hybrid', [], [], false],
            ['on_site', 'remote', [], ['work_mode_differs'], false],
            ['any', 'on_site', [], [], false],
            [null, 'on_site', [], [], false],
        ] as [$wanted, $offered, $conflicts, $confirm, $blocking]) {
            $rules = $this->assertRules($conflicts, $confirm, ['work_mode' => $offered], ['work_arrangement' => $wanted]);
            $this->assertSame($blocking, $rules['conflicts'][0]['blocking'] ?? false);
        }
    }

    public function test_only_a_salary_that_is_lower_in_any_reading_is_a_conflict(): void
    {
        foreach ([
            [['salary_max' => 41999.99, 'salary_period' => 'year'], 'year', ['salary'], []],
            [['salary_max' => 42000, 'salary_period' => 'year'], 'year', [], []],
            // 3000 a month may be 14 payments.
            [['salary_max' => 3000, 'salary_period' => 'month'], 'year', [], []],
            [['salary_max' => 2999, 'salary_period' => 'month'], 'year', ['salary'], []],
            [['salary_max' => 300, 'salary_period' => 'day'], 'year', [], ['salary_unclear']],
            [['salary_max' => 30000, 'salary_currency' => 'USD'], 'year', [], ['salary_unclear']],
            [['salary_min' => 30000, 'salary_max' => null], 'year', [], ['salary_unclear']],
            [['salary_min' => 50000, 'salary_max' => null], 'year', [], []],
            [['salary_max' => null], 'year', [], ['salary_unknown']],
        ] as [$salary, $period, $conflicts, $confirm]) {
            $this->assertRules($conflicts, $confirm, $salary, ['salary_amount' => 42000, 'salary_period' => $period]);
        }

        $this->assertRules(['salary'], [], ['salary_max' => 23999], ['salary_amount' => 2000, 'salary_period' => 'month']);
    }

    public function test_an_advert_with_little_detail_has_only_unknowns(): void
    {
        $nothing = ['location' => null, 'work_mode' => null, 'salary_max' => null];

        $this->assertRules([], ['work_mode_unknown', 'place_unknown', 'salary_unknown'], $nothing, [
            'excluded_locations' => ['Porto'], 'work_arrangement' => 'remote', 'salary_amount' => 1, 'salary_period' => 'year',
        ]);
        $this->assertRules([], ['work_mode_unknown', 'place_unknown', 'salary_unknown'], $nothing, null);
    }

    /**
     * @param  list<string>  $conflicts
     * @param  list<string>  $confirm
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>|null  $preferences
     * @return array{conflicts: list<array{code: string, blocking: bool}>, confirm: list<string>}
     */
    private function assertRules(array $conflicts, array $confirm, array $job, ?array $preferences): array
    {
        $rules = FitRules::check(new JobPosting([...self::SALARY, 'location' => 'Lisboa', 'work_mode' => 'on_site', ...$job]), $preferences);

        $this->assertSame($conflicts, array_column($rules['conflicts'], 'code'));
        $this->assertSame($confirm, $rules['confirm']);

        return $rules;
    }
}
