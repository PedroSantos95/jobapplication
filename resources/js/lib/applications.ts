import type { CareerFact, MissingItem } from './careerFacts.ts';
import { taskError } from './helperTasks.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

export type ApplicationState = 'draft' | 'in_review' | 'approved';
export type DraftLanguage = 'pt' | 'en';
export type DraftPart = 'cv' | 'letter' | 'email';

/** What is needed before the AI can be asked. */
export type Readiness = {
    missing: MissingItem[];
    helper: 'none' | 'away' | 'ready';
};

export type ApplicationSummary = {
    id: number;
    job_title: string;
    job_company: string;
    state: ApplicationState;
    created_at: string;
};

export type Application = ApplicationSummary & {
    job_posting_id: number | null;
    job_url: string | null;
    language: DraftLanguage;
};

export type DraftVersion = {
    version: number;
    language: DraftLanguage;
    created_at: string;
};

/** A text with the facts of the profile it relies on. */
export type SourcedText = { text: string; fact_ids: string[] };

type Copied = { fact_id: string } & CareerFact['data'];
type Entry = Copied & { lines: SourcedText[] };

export type DraftMessage = {
    greeting: string;
    paragraphs: SourcedText[][];
    closing: string;
    signature: string;
};

/** As `SaveApplicationDraft` describes it. */
export type DraftContent = {
    cv: {
        contact: Copied;
        summary: SourcedText[];
        experiences: Entry[];
        projects: Entry[];
        education: Entry[];
        skills: Copied[];
        languages: Copied[];
        certifications: Copied[];
        links: Copied[];
    };
    letter: DraftMessage;
    email: DraftMessage & { subject: string };
    missing_requirements: string[];
};

export type DraftChecks = {
    numbers: {
        part: DraftPart;
        text: string;
        number: string;
        in_advert: boolean;
    }[];
    renamed: { name: string; original: string }[];
    unsourced: { part: DraftPart; text: string }[];
};

export type Draft = {
    version: number;
    content: DraftContent;
    checks: DraftChecks;
};

export const draftLanguages = (['pt', 'en'] as const).map((value) => ({
    value,
    label: t(`applications.language.${value}`),
}));

export function canAsk(readiness: Readiness): boolean {
    return readiness.missing.length === 0 && readiness.helper !== 'none';
}

export function paragraphText(paragraph: SourcedText[]): string {
    return paragraph.map((sentence) => sentence.text).join(' ');
}

/**
 * Why the last request ended without a new version, or null when it is still
 * going or went well.
 */
export function stoppedReason(
    task: Pick<HelperTask, 'state' | 'error_code'> | null,
): string | null {
    if (
        task === null ||
        !['failed', 'waiting_for_user', 'cancelled'].includes(task.state)
    ) {
        return null;
    }

    return task.error_code === null
        ? t('applications.task_cancelled')
        : taskError(task.error_code);
}
