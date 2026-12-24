import type { ApplicationSummary } from './applications.ts';
import { dayOf, formatDay, formatMoment } from './dates.ts';
import { t } from './i18n.ts';

/** Something that needs the person, as `App\Support\FollowUps` describes it. */
export type FollowUp = {
    /** `follow_up` and `close` are worked out by the app. */
    kind: 'interview' | 'own' | 'follow_up' | 'close';
    application: ApplicationSummary;
    reminder_id: number | null;
    /** The sending that an automatic one is about. */
    event_id: number | null;
    remind_on: string | null;
    note: string | null;
    interview_at: string | null;
    sent_at: string | null;
    waiting_days: number | null;
};

export type ReminderChoice = 'done' | 'postponed' | 'dismissed';

export function followUpKey(item: FollowUp): string {
    return [
        item.kind,
        item.application.id,
        item.reminder_id ?? item.event_id ?? item.interview_at,
    ].join('-');
}

export function isAutomatic(item: FollowUp): boolean {
    return item.kind === 'follow_up' || item.kind === 'close';
}

/** When it is, or since when it waits. */
export function followUpTime(item: FollowUp): string {
    if (item.interview_at !== null) {
        return formatMoment(item.interview_at);
    }

    if (item.sent_at !== null) {
        const days = item.waiting_days ?? 0;

        return t(days === 1 ? 'follow_ups.waiting_one' : 'follow_ups.waiting', {
            day: formatDay(dayOf(item.sent_at)),
            days,
        });
    }

    return t('follow_ups.on_day', { day: formatDay(item.remind_on ?? '') });
}

/** An interview is not a reminder. Closing is what is done about the last one. */
export function choicesFor(item: FollowUp): ReminderChoice[] {
    return {
        interview: [],
        own: ['done', 'postponed', 'dismissed'] as const,
        follow_up: ['done', 'postponed', 'dismissed'] as const,
        close: ['postponed', 'dismissed'] as const,
    }[item.kind].slice();
}

/** What says which automatic reminder a request is about. */
export function automaticData(
    item: FollowUp,
): { kind: string; event: number | null } | Record<string, never> {
    return isAutomatic(item) ? { kind: item.kind, event: item.event_id } : {};
}
