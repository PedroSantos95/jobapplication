import type { JobFeedProblem } from './admin.ts';
import { formatMoment } from './dates.ts';
import { t } from './i18n.ts';
import type { JobSource } from './jobs.ts';

/** A company the person follows. */
export type Company = {
    id: number;
    name: string;
    source: JobSource;
    /** Its page, for people. */
    url: string;
    open_jobs: number;
    importing: boolean;
    finished_at: string | null;
    problem: JobFeedProblem | null;
};

/** What a company's page has, before following it. */
export type FoundCompany = {
    name: string;
    source: JobSource;
    total: number;
    /** Those in Portugal or remote. */
    wanted: number;
};

export function companySummary(company: Company): string {
    return [
        t(`jobs.source.${company.source}`),
        t('companies.open_jobs', { count: company.open_jobs }),
        company.finished_at &&
            t('companies.imported_at', {
                time: formatMoment(company.finished_at),
            }),
    ]
        .filter(Boolean)
        .join(' · ');
}

export function foundText({ total, wanted }: FoundCompany): string {
    return total === 0
        ? t('companies.found_none')
        : t('companies.found_jobs', { total, wanted });
}
