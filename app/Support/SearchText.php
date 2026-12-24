<?php

namespace App\Support;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Text without accents or case, so "Programação" and "programacao" are the
 * same. Used to search and compare, never to show.
 */
class SearchText
{
    private const int MAX_TERMS = 20;

    public static function fold(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KD) ?: $text;

        return Str::squish(mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $text)));
    }

    /**
     * Keeps the signs that tell C, C++ and C# apart.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}+#]+/u', self::fold($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * What to look for: each word, or several between quotes.
     *
     * @return list<string>
     */
    public static function terms(string $typed): array
    {
        preg_match_all('/"([^"]+)"|[^\s"]+/u', self::fold(str_replace(['“', '”', '«', '»'], '"', $typed)), $matches, PREG_SET_ORDER);
        $terms = array_map(fn (array $match) => trim($match[1] ?? $match[0]), $matches);

        return array_slice(array_values(array_unique(array_filter($terms, fn (string $term) => $term !== ''))), 0, self::MAX_TERMS);
    }

    /** For `like ... escape '!'`, wherever it is in the text. */
    public static function pattern(string $term): string
    {
        return '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
