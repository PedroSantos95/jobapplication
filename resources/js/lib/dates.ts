/**
 * Times are stored in UTC and shown in this timezone. A day is `2027-01-05`.
 */
export const displayTimeZone = 'Europe/Lisbon';

/** The calendar day of an instant, for example a stored UTC time. */
export function dayOf(instant: string | Date): string {
    const parts = new Intl.DateTimeFormat('en', {
        timeZone: displayTimeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date(instant));
    const part = (type: string) =>
        parts.find((candidate) => candidate.type === type)?.value;

    return `${part('year')}-${part('month')}-${part('day')}`;
}

export function today(): string {
    return dayOf(new Date());
}

/** Show an instant as day and time, for example `05/01/2027, 09:30`. */
export function formatMoment(instant: string | Date): string {
    const time = new Intl.DateTimeFormat('pt-PT', {
        timeZone: displayTimeZone,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(new Date(instant));

    return `${formatDay(dayOf(instant))}, ${time}`;
}

/** Show a day as dd/mm/aaaa, for example `05/01/2027`. */
export function formatDay(day: string): string {
    return day.split('-').reverse().join('/');
}
