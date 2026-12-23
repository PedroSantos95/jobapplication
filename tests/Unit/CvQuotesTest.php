<?php

namespace Tests\Unit;

use App\Support\CvQuotes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CvQuotesTest extends TestCase
{
    private const string CV = "Ana Exemplo Experiência\nReduziu o tempo de resposta da API em 40 por cento, depois de medir e\nLisboa\nreescrever as consultas mais lentas da aplicação.\nLíngua: inglês. Usa C++ e fer ramentas.";

    /**
     * @return array<string, array{string, bool}>
     */
    public static function quotes(): array
    {
        return [
            'exact' => ['Reduziu o tempo de resposta', true],
            'other case, spaces and punctuation' => ['ANA   exemplo — experiência', true],
            'a word of another column in the middle' => ['depois de medir e reescrever as consultas mais lentas', true],
            'a word split by the layout' => ['Usa C++ e ferramentas', true],
            'a short name' => ['C++', true],
            'part of a word' => ['ingl', false],
            'another language with the same letter' => ['C', false],
            'another number' => ['Reduziu o tempo de resposta da API em 60 por cento', false],
            'words far apart' => ['Ana reescrever consultas inglês', false],
            'not there' => ['Doutoramento em Harvard', false],
            'empty' => ['', false],
            'only punctuation' => [' – ', false],
        ];
    }

    #[DataProvider('quotes')]
    public function test_it_finds_only_what_the_cv_says(string $quote, bool $found): void
    {
        $this->assertSame($found, (new CvQuotes(self::CV))->has($quote));
    }
}
