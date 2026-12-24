const MONTHS = [
    'jan',
    'feb',
    'mar',
    'apr',
    'may',
    'jun',
    'jul',
    'aug',
    'sep',
    'oct',
    'nov',
    'dec',
];

const MINUTE_MS = 60_000;
const DAY_MS = 24 * 60 * MINUTE_MS;

/** An hour that has just passed is not tomorrow's. */
const JUST_NOW_MS = 10 * MINUTE_MS;

/** No plan has a limit longer than a month. */
const MAX_MS = 31 * DAY_MS;

/**
 * How long until a plan limit resets, from what the AI said about it, such as
 * "resets 3pm" or "try again at Jan 5th, 2027 3:00 PM". Null when it does not
 * say, or not in a way that is certain. One minute is added, because the
 * texts have no seconds.
 */
export function timeToReset(text: string, now = new Date()): number | null {
    const reset =
        fromTimestamp(text) ?? fromDuration(text, now) ?? fromClock(text, now);
    const wait = reset === null ? 0 : reset - now.getTime();

    return wait > 0 && wait <= MAX_MS ? wait + MINUTE_MS : null;
}

/** "usage limit reached|1799074800" */
function fromTimestamp(text: string): number | null {
    const seconds = /limit reached\|(\d{10})\b/i.exec(text)?.[1];

    return seconds === undefined ? null : Number(seconds) * 1000;
}

/** "try again in 2 days 3 hours 5 minutes" */
function fromDuration(text: string, now: Date): number | null {
    const said = /(?:resets|try again) in ([\w ,]+)/i.exec(text)?.[1] ?? '';
    const amount = (unit: string) =>
        Number(new RegExp(`(\\d+) ?${unit}`, 'i').exec(said)?.[1] ?? 0);
    const wait =
        amount('d(?:ays?)?\\b') * DAY_MS +
        amount('h(?:ours?|rs?)?\\b') * 60 * MINUTE_MS +
        amount('m(?:in(?:ute)?s?)?\\b') * MINUTE_MS;

    return wait === 0 ? null : now.getTime() + wait;
}

/** "resets Jan 5, 3pm (Europe/Lisbon)", in the time of this computer. */
function fromClock(text: string, now: Date): number | null {
    const [, month, day, year, hour, minute, half, zone] =
        /(?:resets|try again)(?: at| on)? (?:([a-z]{3})[a-z]* (\d{1,2})(?:st|nd|rd|th)?,?(?: (\d{4}),?)?(?: at)? )?(\d{1,2})(?::(\d{2}))? ?([ap])m\b(?: \(([^)]+)\))?/i.exec(
            text,
        ) ?? [];

    if (
        hour === undefined ||
        half === undefined ||
        Number(hour) < 1 ||
        Number(hour) > 12 ||
        // Another zone would need its own rules, and is not expected.
        (zone !== undefined &&
            zone !== Intl.DateTimeFormat().resolvedOptions().timeZone)
    ) {
        return null;
    }

    const at = new Date(now);
    at.setHours(
        (Number(hour) % 12) + (half.toLowerCase() === 'p' ? 12 : 0),
        Number(minute ?? 0),
        0,
        0,
    );

    if (month !== undefined) {
        const index = MONTHS.indexOf(month.toLowerCase());

        if (index === -1) {
            return null;
        }

        at.setFullYear(Number(year ?? now.getFullYear()), index, Number(day));

        // In December a limit may reset in January.
        if (year === undefined && at.getTime() < now.getTime() - DAY_MS) {
            at.setFullYear(now.getFullYear() + 1);
        }

        return at.getTime();
    }

    if (at.getTime() <= now.getTime() - JUST_NOW_MS) {
        at.setDate(at.getDate() + 1);
    }

    return at.getTime();
}
