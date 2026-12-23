<?php

namespace App\Support;

/**
 * Puts what the person typed into the content of a version. They send plain
 * text and the IDs of the entries that stay. Dates, levels and links are not
 * text, so they come from the version, like the facts behind each line.
 *
 * SaveApplicationDraft describes the content, ApplicationEditRequest the
 * changes.
 *
 * @phpstan-import-type Sourced from TextSources
 */
class DraftEdits
{
    /** The fields of each CV section that are text, and whether they are required. */
    public const array FIELDS = [
        'experiences' => ['role' => true, 'employer' => true, 'location' => false],
        'projects' => ['name' => true],
        'education' => ['qualification' => true, 'institution' => true],
        'skills' => ['name' => false],
        'languages' => ['name' => false],
        'certifications' => ['name' => false, 'issuer' => false],
    ];

    /** Sections with lines under each entry. In the others, no name removes the item. */
    public const array WITH_LINES = ['experiences', 'projects', 'education'];

    public const array CONTACT = ['name' => true, 'email' => true, 'phone' => false, 'location' => false];

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function apply(array $content, array $changes): array
    {
        $cv = $content['cv'];
        $cv['contact'] = self::fields($cv['contact'], $changes['cv']['contact'], self::CONTACT);
        $cv['summary'] = array_merge(...TextSources::paragraphs($cv['summary'], $changes['cv']['summary']));

        foreach (self::FIELDS as $section => $fields) {
            $cv[$section] = self::section($section, $cv[$section], $changes['cv'][$section], $fields);
        }

        return [
            ...$content,
            'cv' => $cv,
            'letter' => self::message($content['letter'], $changes['letter']),
            'email' => self::message($content['email'], $changes['email']),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $changes
     * @param  array<string, bool>  $fields
     * @return list<array<string, mixed>>
     */
    private static function section(string $section, array $items, array $changes, array $fields): array
    {
        $changes = array_column($changes, null, 'fact_id');
        $hasLines = in_array($section, self::WITH_LINES, true);
        $kept = [];

        foreach ($items as $item) {
            $change = $changes[$item['fact_id']] ?? null;

            if ($change === null || (! $hasLines && self::text($change['name'] ?? null) === null)) {
                continue;
            }

            $item = self::fields($item, $change, $fields);

            if ($hasLines) {
                $item['lines'] = TextSources::lines($item['lines'], (string) ($change['lines'] ?? ''));
            }

            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * @param  array{paragraphs: list<list<Sourced>>, ...<string, mixed>}  $message
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function message(array $message, array $changes): array
    {
        foreach (['subject', 'greeting', 'closing', 'signature'] as $field) {
            if (isset($message[$field])) {
                $message[$field] = trim($changes[$field]);
            }
        }

        $message['paragraphs'] = TextSources::paragraphs(array_merge(...$message['paragraphs']), $changes['body']);

        return $message;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $changes
     * @param  array<string, bool>  $fields
     * @return array<string, mixed>
     */
    private static function fields(array $item, array $changes, array $fields): array
    {
        foreach (array_keys($fields) as $field) {
            $value = self::text($changes[$field] ?? null);

            if ($value !== self::text($item[$field] ?? null)) {
                $item[$field] = $value;
            }
        }

        return $item;
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
