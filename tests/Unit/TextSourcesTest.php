<?php

namespace Tests\Unit;

use App\Support\TextSources;
use PHPUnit\Framework\TestCase;

class TextSourcesTest extends TestCase
{
    private const array SENTENCES = [
        ['text' => 'Trabalho na Faturas Exemplo, S.A. desde 2021.', 'fact_ids' => ['job']],
        ['text' => 'Reduzi o tempo de resposta em 40%.', 'fact_ids' => ['faster']],
        ['text' => 'Gostava de conversar.', 'fact_ids' => []],
    ];

    public function test_untouched_text_comes_back_as_it_was(): void
    {
        $text = "Trabalho na Faturas Exemplo, S.A. desde 2021. Reduzi o tempo de resposta em 40%.\r\n\r\nGostava de conversar.";

        $this->assertSame(
            [[self::SENTENCES[0], self::SENTENCES[1]], [self::SENTENCES[2]]],
            TextSources::paragraphs(self::SENTENCES, $text),
        );
    }

    public function test_a_changed_sentence_keeps_its_facts_and_a_new_one_has_none(): void
    {
        $text = 'Olá a todos. Reduzi o tempo de resposta em 60%. Trabalho na Faturas Exemplo, S.A. desde 2021. Também falo chinês.';

        $this->assertSame([[
            ['text' => 'Olá a todos. Reduzi o tempo de resposta em 60%.', 'fact_ids' => ['faster']],
            self::SENTENCES[0],
            ['text' => 'Também falo chinês.', 'fact_ids' => []],
        ]], TextSources::paragraphs(self::SENTENCES, $text));
    }

    public function test_a_sentence_inside_another_is_not_untouched(): void
    {
        $result = TextSources::paragraphs([['text' => 'gosto de PHP.', 'fact_ids' => ['php']]], 'Não gosto de PHP.');

        $this->assertSame('Não gosto de PHP.', $result[0][0]['text']);
        $this->assertCount(1, $result[0]);
    }

    public function test_lines_can_move_change_and_go(): void
    {
        $lines = [
            ['text' => 'Reduzi o tempo de resposta em 40%', 'fact_ids' => ['faster']],
            ['text' => 'Escrevi testes automáticos', 'fact_ids' => ['tests']],
            ['text' => 'Acompanhei clientes', 'fact_ids' => ['support']],
        ];

        $this->assertSame([
            ['text' => 'Escrevi testes automáticos', 'fact_ids' => ['tests']],
            ['text' => 'Reduzi a resposta para metade do tempo', 'fact_ids' => ['faster']],
            ['text' => 'Ganhei um prémio', 'fact_ids' => []],
        ], TextSources::lines($lines, "Escrevi testes automáticos\n\n  Reduzi a resposta  para metade do tempo\nGanhei um prémio"));
        $this->assertSame([], TextSources::lines($lines, ''));
    }
}
