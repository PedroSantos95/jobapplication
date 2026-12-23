import type { DraftFact } from './applications.ts';
import { factText } from './applications.ts';
import { factDetails, factTitle, toFormValue } from './careerFacts.ts';
import { t } from './i18n.ts';
import { formatPlace, formatSalary } from './jobs.ts';
import type { Job } from './jobs.ts';

export type FitRecommendation = 'apply' | 'maybe' | 'skip';

export type FitSummary = {
    /** From 0 to 100. Null when nothing could be compared. */
    score: number | null;
    recommendation: FitRecommendation;
    /** The profile or the advert changed since. */
    outdated: boolean;
};

export type FitRequirement = {
    text: string;
    /** Null when it is not in the advert. Such a requirement does not count. */
    quote: string | null;
    importance: 'required' | 'preferred';
    status: 'met' | 'partial' | 'missing' | 'unclear';
    fact_ids: string[];
};

/** As `FitRules` finds them, without AI. */
export type FitConflict = {
    code: 'place_excluded' | 'work_mode' | 'salary';
    blocking: boolean;
};
export type FitConfirm =
    | 'work_mode_unknown'
    | 'work_mode_differs'
    | 'place_unknown'
    | 'place_may_be_excluded'
    | 'place_not_listed'
    | 'salary_unknown'
    | 'salary_unclear';

export type JobFit = FitSummary & {
    assessed_at: string;
    conflicts: FitConflict[];
    confirm: FitConfirm[];
    requirements: FitRequirement[];
    questions: { text: string; quote: string | null }[];
    /** The facts cited, as they were then, by ID. */
    facts: Record<string, DraftFact>;
};

type RuledJob = Pick<
    Job,
    | 'location'
    | 'country'
    | 'work_mode'
    | 'salary_min'
    | 'salary_max'
    | 'salary_currency'
    | 'salary_period'
>;

export function scoreLabel({ score }: Pick<FitSummary, 'score'>): string {
    return score === null
        ? t('jobs.fit.no_score')
        : t('jobs.fit.score', { score });
}

function details(job: RuledJob) {
    return {
        place: formatPlace(job),
        mode: job.work_mode ? t(`jobs.work_mode.${job.work_mode}`) : '',
        salary: formatSalary(job),
    };
}

export function conflictText(conflict: FitConflict, job: RuledJob): string {
    return t(`jobs.fit.conflict.${conflict.code}`, details(job));
}

/** What the person has, first what the advert demands. */
export function matches({ requirements }: Pick<JobFit, 'requirements'>) {
    return byImportance(
        requirements.filter(({ status }) =>
            ['met', 'partial'].includes(status),
        ),
    );
}

export function missing({ requirements }: Pick<JobFit, 'requirements'>) {
    return byImportance(
        requirements.filter(({ status }) => status === 'missing'),
    );
}

/** What nobody can tell from the advert: unknown, and not a failure. */
export function toConfirm(
    fit: Pick<JobFit, 'confirm' | 'requirements' | 'questions'>,
    job: RuledJob,
): { text: string; quote: string | null }[] {
    return [
        ...fit.confirm.map((code) => ({
            text: t(`jobs.fit.confirm.${code}`, details(job)),
            quote: null,
        })),
        ...fit.requirements
            .filter(({ status }) => status === 'unclear')
            .map(({ text, quote }) => ({
                text: t(
                    quote === null
                        ? 'jobs.fit.not_in_advert'
                        : 'jobs.fit.unclear',
                    { text },
                ),
                quote,
            })),
        ...fit.questions,
    ];
}

/** A cited fact in words, with the job an achievement belongs to. */
export function citedFact(id: string, facts: JobFit['facts']): string {
    const fact = facts[id];

    if (!fact) {
        return '';
    }

    const parent = fact.parent_id === null ? null : facts[fact.parent_id];

    return parent ? `${factText(fact)} (${factText(parent)})` : describe(fact);
}

/** With what makes it a reason, such as the dates of a job. */
function describe(fact: DraftFact): string {
    switch (fact.kind) {
        case 'experience':
        case 'language':
            return `${factTitle(fact)} · ${factDetails(fact)}`;
        case 'contact':
            // The AI only gets the location.
            return toFormValue(fact.data.location);
        default:
            return factText(fact);
    }
}

function byImportance(requirements: FitRequirement[]): FitRequirement[] {
    const order = { required: 0, preferred: 1 };

    return requirements.toSorted(
        (a, b) => order[a.importance] - order[b.importance],
    );
}
