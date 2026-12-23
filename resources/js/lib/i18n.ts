import messages from '../../../lang/pt_PT.json' with { type: 'json' };

export type TranslationKey = keyof typeof messages;

/**
 * Translate a key from `lang/pt_PT.json`, the file Laravel's `__()` also
 * reads. `:name` placeholders are filled from `replacements`.
 */
export function t(
    key: TranslationKey,
    replacements: Record<string, string | number> = {},
): string {
    return messages[key].replace(/:([a-z_]+)/g, (placeholder, name: string) =>
        name in replacements ? String(replacements[name]) : placeholder,
    );
}
