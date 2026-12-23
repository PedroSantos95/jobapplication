<?php

namespace Tests\Unit;

use App\Support\HtmlToText;
use PHPUnit\Framework\TestCase;

class HtmlToTextTest extends TestCase
{
    public function test_paragraphs_lists_and_breaks_are_kept(): void
    {
        $this->assertSame(
            "Título\n\nPrimeira linha\nSegunda & última\n\n• PHP\n• Vue",
            HtmlToText::convert("<h2>Título</h2>\n<div><p>Primeira\n linha<br>Segunda &amp; última</p><ul>\n<li> PHP </li>\n<li><p>Vue</p></li></ul></div>"),
        );
    }

    public function test_code_is_removed(): void
    {
        $text = HtmlToText::convert('<p>Olá</p><script>alert(1)</script><style>p{}</style><img src=x onerror=alert(2)><iframe src="x">b</iframe>');

        $this->assertSame('Olá', $text);
    }

    public function test_html_encoded_twice_is_read_once_more(): void
    {
        $this->assertSame("Olá\n\nFim", HtmlToText::convert('&lt;p&gt;Olá&lt;/p&gt;&lt;p&gt;Fim&lt;/p&gt;'));
    }

    public function test_plain_text_keeps_its_lines(): void
    {
        $this->assertSame("Linha um\nLinha dois\n\nFim", HtmlToText::convert("Linha um\r\nLinha dois\n\n\n\nFim"));
    }
}
