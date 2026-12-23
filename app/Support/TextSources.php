<?php

namespace App\Support;

/**
 * Keeps the facts behind a text while the person edits it as plain text.
 *
 * What was not touched keeps its facts, also when it moved. What changed takes
 * the facts of the original it still resembles. What is new has none, so
 * DraftChecks points it out.
 *
 * @phpstan-type Sourced array{text: string, fact_ids: list<string>}
 */
class TextSources
{
    /** How many of the words that matter two texts share, from 0 to 1. */
    private const float RESEMBLES = 0.5;

    /**
     * One text per line.
     *
     * @param  list<Sourced>  $original
     * @return list<Sourced>
     */
    public static function lines(array $original, string $text): array
    {
        $parts = array_map(fn (string $line) => [$line], self::split($text));

        return array_merge(...self::match($original, $parts, whole: true));
    }

    /**
     * Paragraphs of sentences, one paragraph per line. Empty lines do not
     * count.
     *
     * @param  list<Sourced>  $original
     * @return list<list<Sourced>>
     */
    public static function paragraphs(array $original, string $text): array
    {
        return self::match($original, array_map(fn (string $line) => [$line], self::split($text)), whole: false);
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        $lines = array_map(self::squish(...), preg_split('/\R/u', $text) ?: []);

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
    }

    /**
     * @param  list<Sourced>  $original
     * @param  list<list<string|Sourced>>  $groups  Text still without facts, by paragraph
     * @param  bool  $whole  Whether only a whole line counts as untouched
     * @return list<list<Sourced>>
     */
    private static function match(array $original, array $groups, bool $whole): array
    {
        $changed = [];

        foreach ($original as $sourced) {
            if (! self::place($sourced, $groups, $whole)) {
                $changed[] = $sourced;
            }
        }

        return array_map(fn (array $parts) => array_map(fn (string|array $part) => is_array($part) ? $part : [
            'text' => $part,
            'fact_ids' => array_values(array_unique(array_merge(...array_map(
                fn (array $sourced) => self::resemble($sourced['text'], $part) ? $sourced['fact_ids'] : [],
                $changed,
            )))),
        ], $parts), $groups);
    }

    /**
     * Put an original where its text still stands, word for word.
     *
     * @param  Sourced  $sourced
     * @param  list<list<string|Sourced>>  $groups
     */
    private static function place(array $sourced, array &$groups, bool $whole): bool
    {
        $wanted = preg_quote(self::squish($sourced['text']), '/');
        // A sentence starts after another one, not in the middle of it.
        $pattern = $whole ? "/^()({$wanted})()$/u" : "/^(|.*[.!?…:»\"”)] )({$wanted})(| .*)$/u";

        foreach ($groups as $group => $parts) {
            foreach ($parts as $index => $part) {
                if (is_string($part) && preg_match($pattern, $part, $found) === 1) {
                    $pieces = [trim($found[1]), $sourced, trim($found[3])];
                    array_splice($groups[$group], $index, 1, array_filter($pieces, fn (string|array $piece) => $piece !== ''));

                    return true;
                }
            }
        }

        return false;
    }

    private static function resemble(string $one, string $other): bool
    {
        $one = self::words($one);
        $other = self::words($other);
        $shortest = min(count($one), count($other));

        return $shortest > 0 && count(array_intersect($one, $other)) / $shortest >= self::RESEMBLES;
    }

    /**
     * Without short ones such as "de" and "the", unless there is nothing else.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $found);
        $words = array_values(array_unique($found[0]));
        $long = array_values(array_filter($words, fn (string $word) => mb_strlen($word) > 3 || preg_match('/\d/', $word) === 1));

        return $long === [] ? $words : $long;
    }

    private static function squish(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
