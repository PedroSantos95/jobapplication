<?php

namespace Tests\Unit;

use App\Enums\WorkMode;
use App\Support\JobPlaces;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class JobPlacesTest extends TestCase
{
    /**
     * @param  list<string|null>  $expected  Location, country and work mode
     */
    #[DataProvider('texts')]
    public function test_it_reads_what_companies_write(string $text, array $expected, bool $wanted): void
    {
        $places = JobPlaces::read([[$text, null]]);

        $this->assertSame($expected, [$places->location, $places->country, $places->mode?->value]);
        $this->assertSame($wanted, $places->isWanted());
    }

    /**
     * @return array<string, array{string, list<string|null>, bool}>
     */
    public static function texts(): array
    {
        return [
            'town and country' => ['Lisbon, Portugal', ['Lisboa', 'PT', null], true],
            'only the town' => ['Porto', ['Porto', 'PT', null], true],
            'an office' => ['Lisbon Office', ['Lisboa', 'PT', null], true],
            'the country first' => ['Portugal - Braga', ['Braga', 'PT', null], true],
            'another town with that name' => ['Santarém, Brazil', ['Santarém', 'BR', null], false],
            'a longer name' => ['Porto Alegre', ['Porto Alegre', null, null], false],
            'hybrid' => ['Lisbon (Hybrid)', ['Lisboa', 'PT', 'hybrid'], true],
            'several countries' => ['Lisbon, Portugal / Madrid, Spain', ['Lisboa, Portugal / Madrid, Spain', null, null], true],
            'elsewhere' => ['Berlin, Germany', ['Berlin', 'DE', null], false],
            'remote anywhere' => ['Remote', [null, null, 'remote'], true],
            'remote in a country' => ['Remote - US', [null, 'US', 'remote'], true],
            'joined' => ['Remote-US', [null, 'US', 'remote'], true],
            'after the country' => ['United States (Remote)', [null, 'US', 'remote'], true],
            'in words' => ['Fully remote within Spain', [null, 'ES', 'remote'], true],
            'remote in a region' => ['Remote, EMEA', ['EMEA', null, 'remote'], true],
            'remote in two countries' => ['Remote - Portugal; Remote - Spain', ['Portugal / Spain', null, 'remote'], true],
            'a state that looks like a country' => ['San Francisco, CA', ['San Francisco, CA', null, null], false],
            'an ambiguous name' => ['Atlanta, Georgia', ['Atlanta, Georgia', null, null], false],
            'nothing' => ['', [null, null, null], false],
        ];
    }

    public function test_what_the_source_says_apart_comes_first(): void
    {
        $places = JobPlaces::read([['Remote', 'US'], ['Lisbon', 'Portugal']], WorkMode::Hybrid);

        $this->assertSame([WorkMode::Hybrid, null, true], [$places->mode, $places->country, $places->inPortugal]);
        $this->assertSame('CA', JobPlaces::read([['Toronto', 'ca']])->country);
    }
}
