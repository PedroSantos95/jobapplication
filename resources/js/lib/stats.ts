import { formatDay } from './dates.ts';
import { t } from './i18n.ts';
import type { TranslationKey } from './i18n.ts';

export const statsPeriods = ['30', '90', 'all'] as const;
export type StatsPeriod = (typeof statsPeriods)[number];

export const statsMeasures = [
    'sent',
    'replied',
    'interview',
    'offer',
    'rejected',
] as const;
export type StatsMeasure = (typeof statsMeasures)[number];

export const statsDimensions = [
    'source',
    'sent_via',
    'language',
    'fit',
] as const;
export type StatsDimension = (typeof statsDimensions)[number];

export type StatsCounts = Record<StatsMeasure, number>;
export type StatsWeek = { start: string; sent: number; replied: number };

/** As `App\Support\ApplicationStats` describes it. */
export type Stats = {
    period: StatsPeriod;
    counts: StatsCounts;
    /** Null while there are too few answers. */
    median_days: number | null;
    /** Weeks start on Monday. Empty when nothing was sent. */
    weeks: StatsWeek[];
    groups: Record<StatsDimension, { key: string; counts: StatsCounts }[]>;
    compare_from: number;
    median_from: number;
};

/** What is next while nothing was sent. */
export type NextStep =
    | 'profile'
    | 'helper'
    | 'job'
    | 'apply'
    | 'open'
    | 'review'
    | 'send';

/** Which applications a number counts, as the address of their list says it. */
export type StatsSelection = {
    period: StatsPeriod;
    measure: StatsMeasure;
    by?: StatsDimension | null;
    group?: string | null;
    week?: string | null;
};

/** A rate in whole points, for example `15%`. */
export function percent(count: number, total: number): string {
    return `${total === 0 ? 0 : Math.round((100 * count) / total)}%`;
}

/** For example `3 de 20`. */
export function outOf(count: number, total: number): string {
    return t('stats.of', { count, total });
}

export function medianText(days: number): string {
    if (days === 0) {
        return t('stats.same_day');
    }

    return days === 1
        ? t('stats.days_one')
        : t('stats.days', { days: String(days).replace('.', ',') });
}

export function groupLabel(by: StatsDimension, group: string): string {
    if (group === 'unknown') {
        return t(`stats.unknown.${by}`);
    }

    const prefix = {
        source: 'jobs.source',
        sent_via: 'applications.sent_via',
        language: 'applications.language',
        fit: 'stats.fit',
    }[by];

    return t(`${prefix}.${group}` as TranslationKey);
}

/** What a list has besides its measure, for example `Últimos 30 dias · Idioma: Inglês`. */
export function selectionText({
    period,
    by,
    group,
    week,
}: StatsSelection): string {
    return [
        t(`stats.period.${period}`),
        ...(by && group
            ? [`${t(`stats.by.${by}`)}: ${groupLabel(by, group)}`]
            : []),
        ...(week ? [t('stats.week', { day: formatDay(week) })] : []),
    ].join(' · ');
}

/** The lines of the chart from the top to zero. Whole numbers, at most five steps. */
export function chartTicks(weeks: StatsWeek[]): number[] {
    const highest = Math.max(
        1,
        ...weeks.map(({ sent, replied }) => Math.max(sent, replied)),
    );
    let step = 1;

    for (let i = 0; highest / step > 5; i++) {
        step = [2, 5, 10][i % 3] * 10 ** Math.floor(i / 3);
    }

    const steps = Math.ceil(highest / step);

    return Array.from({ length: steps + 1 }, (_, i) => (steps - i) * step);
}

/** Whether a week has its day under it. The last one always does. */
export function hasWeekLabel(index: number, total: number): boolean {
    return (total - 1 - index) % (total <= 6 ? 1 : 3) === 0;
}
