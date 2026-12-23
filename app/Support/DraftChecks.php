<?php

namespace App\Support;

use App\Models\ApplicationDraft;

/**
 * What the person should look at in a version before trusting it. Worked out
 * from the content each time, so it also holds after an edit.
 *
 * @phpstan-import-type Fact from DraftFacts
 */
class DraftChecks
{
    /**
     * - `numbers`: numbers that are not in the facts a text relies on.
     * - `renamed`: names, roles and contacts that differ from the profile.
     * - `unsourced`: lines and sentences that rely on no fact.
     *
     * @return array{
     *     numbers: list<array{part: string, text: string, number: string, in_advert: bool}>,
     *     renamed: list<array{name: string, original: string}>,
     *     unsourced: list<array{part: string, text: string}>,
     * }
     */
    public static function of(ApplicationDraft $draft): array
    {
        $application = $draft->application;
        ['cv' => $cv, 'letter' => $letter, 'email' => $email] = $draft->content;
        $title = "{$application->job_title} {$application->job_company}";
        $advert = self::values("{$title} {$application->job_description}");
        $numbers = [];
        $unsourced = [];

        $check = function (string $part, string $text, string $source) use (&$numbers, $advert): void {
            $known = self::values($source);

            foreach (NumberReader::read($text) as $number) {
                if (array_intersect($number['values'], $known) === []) {
                    $numbers[] = [
                        'part' => $part,
                        'text' => $text,
                        'number' => $number['text'],
                        'in_advert' => array_intersect($number['values'], $advert) !== [],
                    ];
                }
            }
        };

        $lines = [...$cv['summary'], ...array_merge(...array_column([...$cv['experiences'], ...$cv['projects'], ...$cv['education']], 'lines'))];

        foreach (['cv' => $lines, 'letter' => array_merge(...$letter['paragraphs']), 'email' => array_merge(...$email['paragraphs'])] as $part => $texts) {
            foreach ($texts as ['text' => $text, 'fact_ids' => $ids]) {
                $check($part, $text, self::source($ids, $draft->facts));

                if ($ids === []) {
                    $unsourced[] = ['part' => $part, 'text' => $text];
                }
            }
        }

        // The subject names the job, which may have a number in its title.
        $check('email', $email['subject'], $title);

        $renamed = [];

        foreach (['contact' => DraftEdits::CONTACT, ...DraftEdits::FIELDS] as $section => $fields) {
            foreach ($section === 'contact' ? [$cv['contact']] : $cv[$section] as $item) {
                foreach (array_keys($fields) as $field) {
                    $name = (string) ($item[$field] ?? '');
                    $original = trim((string) ($draft->facts[$item['fact_id']]['data'][$field] ?? ''));

                    if ($name !== '' && $name !== $original) {
                        $check('cv', $name, $original);
                        $renamed[] = ['name' => $name, 'original' => $original];
                    }
                }
            }
        }

        return ['numbers' => $numbers, 'renamed' => $renamed, 'unsourced' => $unsourced];
    }

    /**
     * Everything the facts say. A result comes with the job it belongs to, so
     * its dates count too.
     *
     * @param  list<string>  $ids
     * @param  array<string, Fact>  $facts
     */
    private static function source(array $ids, array $facts): string
    {
        $parents = array_filter(array_map(fn (string $id) => $facts[$id]['parent_id'], $ids));
        $texts = [];

        foreach (array_unique([...$ids, ...$parents]) as $id) {
            foreach ($facts[$id]['data'] as $value) {
                $texts[] = is_scalar($value) ? (string) $value : '';
            }
        }

        return implode("\n", $texts);
    }

    /**
     * @return list<string>
     */
    private static function values(string $text): array
    {
        return array_merge(...array_column(NumberReader::read($text), 'values'));
    }
}
