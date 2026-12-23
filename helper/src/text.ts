import messages from '../lang/pt_PT.json' with { type: 'json' };

export type TextKey = keyof typeof messages;

/** What the person reads. `:name` placeholders come from `replacements`. */
export function t(
    key: TextKey,
    replacements: Record<string, string> = {},
): string {
    return messages[key].replace(
        /:([a-z_]+)/g,
        (placeholder, name: string) => replacements[name] ?? placeholder,
    );
}

/** One line of the log, with the time in Lisbon. */
export function logLine(message: string, now = new Date()): string {
    const time = new Intl.DateTimeFormat('pt-PT', {
        timeZone: 'Europe/Lisbon',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(now);

    return `${time}  ${message}`;
}
