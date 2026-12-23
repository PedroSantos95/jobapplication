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
};

/** A job in the list, with how well it fits. */
export type ListedJob = JobSummary & {
    fit: FitSummary | null;
    /** The newest request, while it has no answer. */
    fit_task: Pick<HelperTask, 'state' | 'error_code' | 'ai_provider'> | null;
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
    };

/** Whether everybody shares the jobs of a source. */
export const isShared = (source: JobSource): boolean =>
    !['link', 'text', 'linkedin'].includes(source);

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
