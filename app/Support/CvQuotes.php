<?php

namespace App\Support;

use Normalizer;

/**
 * Says whether a piece of text that the AI quoted is in the CV, or in the
 * advert of a job. It compares words, so spaces, line breaks, case and punctuation do not matter.
 */
class CvQuotes
{
    /** Words of another column that may sit between two words of a quote. */
    private const int MAX_GAP = 12;

    /** @var list<string> */
    private array $words;

    private string $text;

    public function __construct(string $cv)
    {
        $this->words = self::words($cv);
        $this->text = implode(' ', $this->words);
    }

    public function has(string $quote): bool
    {
        $words = self::words($quote);

        if ($words === []) {
            return false;
        }

        if (str_contains(" {$this->text} ", ' '.implode(' ', $words).' ')) {
            return true;
        }

        // A layout can split words. Not for short ones, found in any text.
        $joined = implode('', $words);

        return (mb_strlen($joined) >= 12 && str_contains(str_replace(' ', '', $this->text), $joined))
            || $this->hasAcrossColumns($words);
    }

    /**
     * Lines of two columns come out in turns, so a passage of several lines
     * has short pieces of the other column inside.
     *
     * @param  list<string>  $quote
     */
    private function hasAcrossColumns(array $quote): bool
    {
        $allowed = intdiv(count($quote), 4);

        foreach ($allowed === 0 ? [] : array_keys($this->words, $quote[0], true) as $position) {
            $gaps = 0;

            foreach (array_slice($quote, 1) as $word) {
                $next = array_search($word, array_slice($this->words, $position + 1, self::MAX_GAP + 1), true);

                if ($next === false || ($next > 0 && ++$gaps > $allowed)) {
                    continue 2;
                }

                $position += $next + 1;
            }

            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;

        // `+` and `#` tell C++ and C# from C.
        return preg_split('/[^\p{L}\p{M}\p{N}+#]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
