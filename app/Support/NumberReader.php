<?php

namespace App\Support;

/**
 * Finds the numbers in a text, in Portuguese or English, so two texts can be
 * compared: `40 000`, `40.000`, `40,000`, `40k` and `40 mil` are the same.
 *
 * `um`, `uma` and `one` are left out, because they are mostly articles.
 */
class NumberReader
{
    private const array UNITS = [
        'dois' => 2, 'duas' => 2, 'três' => 3, 'quatro' => 4, 'cinco' => 5, 'seis' => 6, 'sete' => 7, 'oito' => 8, 'nove' => 9,
        'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
    ];

    private const array TENS = [
        'vinte' => 20, 'trinta' => 30, 'quarenta' => 40, 'cinquenta' => 50, 'sessenta' => 60, 'setenta' => 70, 'oitenta' => 80, 'noventa' => 90,
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    private const array OTHERS = [
        'dez' => 10, 'onze' => 11, 'doze' => 12, 'treze' => 13, 'catorze' => 14, 'quinze' => 15, 'dezasseis' => 16, 'dezassete' => 17,
        'dezoito' => 18, 'dezanove' => 19, 'cem' => 100, 'cento' => 100, 'mil' => 1000,
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
        'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'hundred' => 100, 'thousand' => 1000,
    ];

    /**
     * Each number as written, with every value it can have: `1.200` is 1200
     * in Portuguese and 1.2 in English.
     *
     * @return list<array{text: string, values: list<string>}>
     */
    public static function read(string $text): array
    {
        $units = implode('|', array_keys(self::UNITS));
        $tens = implode('|', array_keys(self::TENS));
        $others = implode('|', array_keys(self::OTHERS));

        preg_match_all(
            '/(?<digits>(?:\d{1,3}(?:[.,\x{A0}\x{202F} ]\d{3})+(?!\d)|\d+)(?:[.,]\d+)?)'
                .'(?:\s?(?:(?<thousand>mil|k|thousand)|(?<million>milhão|milhões|million|(?-i:M)))(?!\p{L}))?'
                .'(?<percent>\s?%|\s(?:por cento|per ?cent)(?!\p{L}))?'
                ."|(?<!\\p{L})(?:(?<tens>{$tens})(?:(?:\\s+e\\s+|[\\s-])(?<unit>{$units}))?|(?<word>{$units}|(?<!por )(?:{$others})))(?!\\p{L})"
                .'(?<word_percent>\s(?:por cento|per ?cent)(?!\p{L}))?/iu',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );

        return array_map(function (array $match): array {
            $values = $match['digits'] !== null
                ? self::valuesOf($match['digits'], match (true) {
                    ($match['thousand'] ?? null) !== null => 1_000,
                    ($match['million'] ?? null) !== null => 1_000_000,
                    default => 1,
                })
                : [self::wordValue($match)];
            $percent = ($match['percent'] ?? $match['word_percent'] ?? null) !== null ? '%' : '';

            return [
                'text' => trim($match[0]),
                'values' => array_map(fn (float $value) => self::format($value).$percent, $values),
            ];
        }, $matches);
    }

    /**
     * @return list<float>
     */
    private static function valuesOf(string $digits, int $times): array
    {
        $plain = str_replace(["\u{A0}", "\u{202F}", ' '], '', $digits);
        $parts = preg_split('/[.,]/', $plain) ?: [$plain];
        $whole = (float) implode('', $parts);

        if (count($parts) === 1) {
            return [$whole * $times];
        }

        $last = array_pop($parts);
        $decimal = (float) (implode('', $parts).'.'.$last);

        return strlen($last) === 3 ? [$whole * $times, $decimal * $times] : [$decimal * $times];
    }

    /**
     * @param  array<int|string, string|null>  $match
     */
    private static function wordValue(array $match): float
    {
        $value = fn (string $group): int => (self::UNITS + self::TENS + self::OTHERS)[mb_strtolower($match[$group] ?? '')] ?? 0;

        return $value('tens') + $value('unit') + $value('word');
    }

    private static function format(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
