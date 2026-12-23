<?php

namespace Tests\Unit;

use App\Support\NumberReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NumberReaderTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sameNumbers(): array
    {
        return [
            'grouping' => ['40 000 clientes', '40,000 customers'],
            'point grouping' => ['40.000 clientes', '40k customers'],
            'thousand in words' => ['40 mil clientes', '40 000'],
            'decimals' => ['3,5 anos', '3.5 years'],
            'grouping and decimals' => ['1.200,50 €', '€1,200.50'],
            'million' => ['1,2 milhões', '1.2M'],
            'percent' => ['30 por cento', '30%'],
            'percent in words' => ['trinta por cento', '30 percent'],
            'words' => ['cinco pessoas', 'five people'],
            'words and digits' => ['Vinte e cinco pessoas', '25 people'],
            'hyphen' => ['twenty-five', '25'],
            'month' => ['2021-03', '3 2021'],
            'level' => ['B2', 'B2'],
        ];
    }

    #[DataProvider('sameNumbers')]
    public function test_the_same_number_is_found_however_it_is_written(string $one, string $other): void
    {
        $known = array_merge(...array_column(NumberReader::read($other), 'values'));
        $this->assertNotSame([], NumberReader::read($one));

        foreach (NumberReader::read($one) as $number) {
            $this->assertNotSame([], array_intersect($number['values'], $known), "{$number['text']} in {$other}");
        }
    }

    public function test_other_numbers_are_different(): void
    {
        foreach ([['40', '40%'], ['40', '40 mil'], ['B2', 'C1'], ['cinco', '6'], ['3,5', '35']] as [$one, $other]) {
            $this->assertSame([], array_intersect(
                array_column(NumberReader::read($one), 'values')[0],
                array_column(NumberReader::read($other), 'values')[0],
            ), "{$one} and {$other}");
        }
    }

    public function test_articles_and_parts_of_words_are_not_numbers(): void
    {
        $this->assertSame([], NumberReader::read('Uma equipa, um projeto e one team. Milhares de tentativas, dezenas, often, weight.'));
        $this->assertSame(['30 por cento'], array_column(NumberReader::read('Reduzi 30 por cento.'), 'text'));
        $this->assertSame(['5'], array_column(NumberReader::read('Em 5 minutos.'), 'text'));
    }
}
