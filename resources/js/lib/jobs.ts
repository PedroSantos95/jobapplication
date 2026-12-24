import type { FitSummary } from './fit.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

export type WorkMode = 'remote' | 'hybrid' | 'on_site';
export type ContractType =
    | 'full_time'
    | 'part_time'
    | 'contractor'
    | 'temporary'
    | 'internship';
export type SalaryPeriod = 'year' | 'month' | 'week' | 'day' | 'hour';
export type JobSource =
    | 'link'
    | 'text'
    | 'linkedin'
    | 'itjobs'
    | 'greenhouse'
    | 'lever'
    | 'ashby';

type Place = { location: string | null; country: string | null };

type Salary = {
    salary_min: number | string | null;
    salary_max: number | string | null;
    salary_currency: string | null;
    salary_period: SalaryPeriod | null;
};

/** What a page says about a job, to check before saving. */
export type ReadJob = Place &
    Salary & {
        title: string | null;
        company: string | null;
        work_mode: WorkMode | null;
        contract_type: ContractType | null;
        language: string | null;
        description: string | null;
        published_at: string | null;
        expires_at: string | null;
    };

export type JobSummary = Place & {
    id: number;
    source: JobSource;
    title: string;
    company: string;
    work_mode: WorkMode | null;
    added_at: string;
    /** Since when its source no longer has it. */
    closed_at: string | null;
    expired: boolean;
    /** Open for so long that it may not be real any more. */
    old: boolean;
};

/** One of the adverts of the same job. */
export type JobSourceLink = {
    id: number;
    source: JobSource;
    url: string | null;
};

/** A job in the list, with how well it fits. */
export type ListedJob = JobSummary &
    Salary & {
        /** Every advert of this job, also the one shown. */
        sources: JobSourceLink[];
        /** Of any of them. */
        application_id: number | null;
        fit: FitSummary | null;
        /** The newest request, while it has no answer. */
        fit_task: Pick<
            HelperTask,
            'state' | 'error_code' | 'ai_provider'
        > | null;
    };

export type Job = JobSummary &
    Salary & {
        url: string | null;
        contract_type: ContractType | null;
        description: string;
        easy_apply: boolean | null;
        published_at: string | null;
        expires_at: string | null;
        archived_at: string | null;
        /** The other adverts of the same job. */
        same: (JobSourceLink & {
            title: string;
            company: string;
            closed_at: string | null;
        })[];
        /** Whether the person said it is not the same as others. */
        separated: boolean;
    };

/** As in the address of the list. What is not set is not there. */
export type JobFilters = {
    q?: string;
    exclude?: string;
    location?: string;
    work_mode?: WorkMode[];
    source?: JobSource[];
    posted_within?: 'day' | 'week' | 'month';
    salary?: number;
    unknown_salary?: 1;
    score?: number;
    applied?: 0 | 1;
    closed?: 1;
};

export type SavedSearch = { id: number; name: string; filters: JobFilters };

/** The filters as the fields of a form have them. */
export type FilterFields = {
    q: string;
    exclude: string;
    location: string;
    work_mode: WorkMode[];
    source: JobSource[];
    posted_within: string;
    salary: string;
    unknown_salary: boolean;
    score: string;
    applied: string;
    closed: boolean;
};

export function toFields(filters: JobFilters): FilterFields {
    return {
        q: filters.q ?? '',
        exclude: filters.exclude ?? '',
        location: filters.location ?? '',
        work_mode: [...(filters.work_mode ?? [])],
        source: [...(filters.source ?? [])],
        posted_within: filters.posted_within ?? '',
        salary: filters.salary?.toString() ?? '',
        unknown_salary: filters.unknown_salary === 1,
        score: filters.score?.toString() ?? '',
        applied: filters.applied?.toString() ?? '',
        closed: filters.closed === 1,
    };
}

/** Only what is filled in, for the address. The server checks it. */
export function toQuery(
    fields: FilterFields,
): Record<string, string | number | string[]> {
    const salary = String(fields.salary).trim();
    const query = {
        q: fields.q.trim(),
        exclude: fields.exclude.trim(),
        location: fields.location.trim(),
        work_mode: fields.work_mode,
        source: fields.source,
        posted_within: fields.posted_within,
        salary,
        unknown_salary: salary !== '' && fields.unknown_salary ? 1 : '',
        score: fields.score,
        applied: fields.applied,
        closed: fields.closed ? 1 : '',
    };

    return Object.fromEntries(
        Object.entries(query).filter(([, value]) =>
            Array.isArray(value) ? value.length > 0 : value !== '',
        ),
    );
}

/** How many filters are set besides the words to look for. */
export function countFilters(filters: JobFilters): number {
    return Object.keys(filters).filter(
        (name) => name !== 'q' && name !== 'unknown_salary',
    ).length;
}

/** The server always writes the same filters in the same way. */
export function isSameSearch(one: JobFilters, other: JobFilters): boolean {
    return JSON.stringify(one) === JSON.stringify(other);
}

export const workModes = (['remote', 'hybrid', 'on_site'] as const).map(
    (value) => ({ value, label: t(`jobs.work_mode.${value}`) }),
);

export function formatPlace({ location, country }: Place): string {
    const name =
        country &&
        new Intl.DisplayNames('pt-PT', { type: 'region' }).of(country);

    return [location, name === location ? null : name]
        .filter(Boolean)
        .join(', ');
}

export function formatSalary(salary: Salary): string {
    const { salary_min, salary_max, salary_currency, salary_period } = salary;

    if (
        !salary_currency ||
        !salary_period ||
        (salary_min === null && salary_max === null)
    ) {
        return '';
    }

    const money = (amount: number | string) =>
        new Intl.NumberFormat('pt-PT', {
            style: 'currency',
            currency: salary_currency,
            useGrouping: 'always',
            minimumFractionDigits: Number.isInteger(Number(amount)) ? 0 : 2,
            maximumFractionDigits: 2,
        } as Intl.NumberFormatOptions).format(Number(amount));

    let amount: string;

    if (salary_min === null) {
        amount = t('jobs.salary_up_to', { amount: money(salary_max ?? 0) });
    } else if (salary_max === null) {
        amount = t('jobs.salary_from', { amount: money(salary_min) });
    } else if (Number(salary_min) === Number(salary_max)) {
        amount = money(salary_min);
    } else {
        amount = `${money(salary_min)} – ${money(salary_max)}`;
    }

    return `${amount} ${t(`jobs.salary_period.${salary_period}`)}`;
}

/** The site of a link, for example `empresa.example`. */
export function siteOf(url: string): string {
    return new URL(url).hostname.replace(/^www\./, '');
}
