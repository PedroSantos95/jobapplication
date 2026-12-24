<?php

namespace Tests\Unit;

use App\Support\PlaceNames;
use App\Support\SameJob;
use App\Support\SearchText;
use PHPUnit\Framework\TestCase;

class SameJobTest extends TestCase
{
    public function test_company_and_title_are_the_same_however_they_are_written(): void
    {
        $key = SameJob::key('Empresa Exemplo', 'Programador C#');

        foreach ([['EMPRESA EXEMPLO, LDA.', 'Programador C# (m/f/d)'], ['Empresa Exemplo S.A.', 'programador  c# [H/M]'], ['Empresa Exemplo Unipessoal Lda', 'Programador C# m/f']] as [$company, $title]) {
            $this->assertSame($key, SameJob::key($company, $title), "{$company} / {$title}");
        }

        foreach ([['Empresa Exemplo', 'Programador C++'], ['Empresa Exemplo', 'Programador C'], ['Exemplo', 'Programador C#'], ['Empresa Exemplo', 'Programador C# sénior']] as [$company, $title]) {
            $this->assertNotSame($key, SameJob::key($company, $title), "{$company} / {$title}");
        }

        $this->assertNull(SameJob::key('Lda.', 'Programador'));
        $this->assertNull(SameJob::key('Empresa', '(m/f)'));
    }

    public function test_likeness_is_about_the_words_in_order(): void
    {
        $text = 'um dois três quatro cinco seis sete oito nove dez onze doze treze catorze quinze dezasseis dezassete dezoito dezanove vinte';

        $this->assertSame(1.0, SameJob::likeness($text, "• UM, dois.\n\nTres ".substr($text, strlen('um dois três '))));
        $this->assertLessThan(0.1, SameJob::likeness($text, implode(' ', array_reverse(explode(' ', $text)))));
        $this->assertSame(0.0, SameJob::likeness('curto', 'curto'));
    }

    public function test_towns_leave_the_country_out_unless_it_is_all_there_is(): void
    {
        $this->assertSame(['lisboa'], PlaceNames::towns('Lisbon, Portugal', 'PT'));
        $this->assertSame(['lisboa', 'porto'], PlaceNames::towns('Lisboa / Porto', null));
        $this->assertSame(['portugal'], PlaceNames::towns('Portugal', 'PT'));
        $this->assertSame([], PlaceNames::towns(null, 'PT'));
    }

    public function test_what_was_typed_becomes_words_and_expressions(): void
    {
        $this->assertSame(['php', 'engenheiro de dados', 'c++'], SearchText::terms(' PHP  «Engenheiro de Dados» php C++ "" '));
        $this->assertSame(['aberta'], SearchText::terms('"aberta'));
        $this->assertSame([], SearchText::terms(' " " '));
        $this->assertSame('%50!%!_!!%', SearchText::pattern('50%_!'));
    }
}
