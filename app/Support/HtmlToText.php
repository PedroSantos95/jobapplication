<?php

namespace App\Support;

use Dom\HTMLDocument;

/**
 * Turns the HTML of an advert into plain text with its paragraphs and lists.
 */
class HtmlToText
{
    private const string BLOCKS = 'address,article,blockquote,dd,div,dl,dt,h1,h2,h3,h4,h5,h6,hr,li,ol,p,pre,section,table,tr,ul';

    private const string SPACED = 'blockquote,h1,h2,h3,h4,h5,h6,ol,p,table,ul';

    /** Characters that mark where a block starts or ends. */
    private const string LINE = "\x01";

    private const string GAP = "\x02";

    public static function convert(string $html): string
    {
        $tags = 'p|br|div|ul|ol|li|h[1-6]|strong|b|em|i|span|section|table|script';

        // Many sites encode the HTML of the description twice.
        if (! preg_match("~</?({$tags})\b~i", $html) && preg_match("~&lt;/?({$tags})\b~i", $html)) {
            $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
        }

        // Line breaks only count when the HTML has none of its own.
        if (preg_match('~<(p|br|div|ul|ol|li|h[1-6])\b~i', $html)) {
            $html = (string) preg_replace('/\s+/', ' ', $html);
        }

        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body>'.str_replace([self::LINE, self::GAP], '', mb_scrub($html, 'UTF-8')).'</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );

        foreach ($document->querySelectorAll('script,style,noscript,template,iframe,object,svg') as $element) {
            $element->remove();
        }

        foreach ($document->querySelectorAll('br') as $break) {
            $break->replaceWith("\n");
        }

        foreach ($document->querySelectorAll(self::BLOCKS) as $block) {
            $mark = $block->matches(self::SPACED) ? self::GAP : self::LINE;
            $block->prepend($mark.($block->matches('li') ? '• ' : ''));
            $block->append($mark);
        }

        // Blocks that meet, such as two list items, share one break.
        $text = (string) preg_replace('/•[\s\x01\x02]+/u', '• ', $document->body->textContent ?? '');
        $text = (string) preg_replace_callback(
            '/\s*[\x01\x02][\s\x01\x02]*/u',
            fn (array $run) => str_contains($run[0], self::GAP) ? "\n\n" : "\n",
            $text,
        );

        return self::tidy($text);
    }

    /**
     * Plain text without control characters, trailing spaces or long gaps.
     */
    public static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{A0}"], ["\n", "\n", ' '], mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text);
        $text = (string) preg_replace('/ *\n */', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }
}
