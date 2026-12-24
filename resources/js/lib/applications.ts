import { toFormValue } from './careerFacts.ts';
import type { CareerFact, MissingItem } from './careerFacts.ts';
import { taskError } from './helperTasks.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

/** In the order of the board. */
export const applicationStates = [
    'draft',
    'in_review',
    'approved',
    'sending',
    'sent',
    'replied',
    'interview',
    'offer',
    'rejected',
    'withdrawn',
] as const;
export type ApplicationState = (typeof applicationStates)[number];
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
    /** When it got to this state. */
    since: string | null;
    interview_at: string | null;
    /** What may be recorded now. */
    next_states: ApplicationState[];
    /** Goes with every change, so an old page changes nothing. */
    last_change: number | null;
};

export const sentVia = ['email', 'website', 'linkedin', 'other'] as const;

/** One line of the history, as `ApplicationEvent` describes it. */
export type ApplicationEvent = {
    id: number;
    kind: 'change' | 'correction' | 'undo' | 'note';
    from_state: ApplicationState | null;
    to_state: ApplicationState;
    source: 'user' | 'gmail' | 'linkedin' | 'helper';
    sent_via: (typeof sentVia)[number] | null;
    interview_at: string | null;
    note: string | null;
    occurred_at: string;
    recorded_at: string;
    /** A later event says that this one was wrong. */
    corrected: boolean;
};

export type ApplicationHistory = {
    /** Newest first. */
    events: ApplicationEvent[];
    /** The event that can be corrected now. */
    correction: {
        event_id: number;
        back_to: ApplicationState;
        states: ApplicationState[];
    } | null;
};

export type EmailFile = { document: 'cv' | 'letter'; name: string };

/** The last attempt to send it from Gmail, as `ApplicationEmail` describes it. */
export type SentEmail = {
    recipient: string;
    subject: string;
    files: EmailFile[];
    version: number;
    outcome: 'sending' | 'sent' | 'not_sent' | 'unknown';
    started_at: string;
    /** Only the person can tell whether it was sent. */
    needs_check: boolean;
};

/**
 * The columns of the board. `sending` lasts moments, so it only shows while
 * something is there.
 */
export function boardColumns<T extends Pick<ApplicationSummary, 'state'>>(
    applications: T[],
): { state: ApplicationState; applications: T[] }[] {
    return applicationStates
        .map((state) => ({
            state,
            applications: applications.filter((item) => item.state === state),
        }))
        .filter(
            (column) =>
                column.state !== 'sending' || column.applications.length > 0,
        );
}

/** Why the texts can no longer change. */
export function closedNotice(state: ApplicationState): string {
    return state === 'sending' || state === 'withdrawn'
        ? t(`applications.${state}_notice`)
        : t('applications.sent_notice');
}

/** The label of the day of a change. */
export function dayLabel(state: string): string {
    return state === 'sent' || state === 'replied' || state === 'interview'
        ? t(`applications.status.field.day_${state}`)
        : t('applications.status.field.day');
}

export type Application = ApplicationSummary & {
    job_posting_id: number | null;
    job_url: string | null;
    /** Where to apply. Null when there is no link that is safe to open. */
    form_url: string | null;
    job_description: string;
    language: DraftLanguage;
    /** False once it was sent. */
    editable: boolean;
};

/** Only for an approval that still fits the newest version. */
export type Approval = {
    version: number;
    approved_at: string;
    approved_by: string;
};

export type DraftVersion = {
    version: number;
    language: DraftLanguage;
    /** The version the person changed. Null when the AI wrote it. */
    edited_from: number | null;
    /** What the person asked the AI to change. */
    request: string | null;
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
    /** Every fact the AI could use, by ID. */
    facts: Record<string, DraftFact>;
    checks: DraftChecks;
};

export type DraftFact = Pick<CareerFact, 'kind' | 'parent_id' | 'data'>;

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
    task: Pick<HelperTask, 'state' | 'error_code' | 'ai_provider'> | null,
): string | null {
    if (
        task === null ||
        !['failed', 'waiting_for_user', 'cancelled'].includes(task.state)
    ) {
        return null;
    }

    return task.error_code === null
        ? t('applications.task_cancelled')
        : taskError(task.error_code, task.ai_provider);
}

/** The sections with text to change, as `DraftEdits` accepts them. */
export const editableFields = {
    experiences: ['role', 'employer', 'location'],
    projects: ['name'],
    education: ['qualification', 'institution'],
    skills: ['name'],
    languages: ['name'],
    certifications: ['name', 'issuer'],
} as const;

export const contactFields = ['name', 'email', 'phone', 'location'] as const;

export type EditableSection = keyof typeof editableFields;
type EditableMessage = Record<
    'greeting' | 'body' | 'closing' | 'signature',
    string
>;

/** The texts of a version as plain text, for the form and its request. */
export type EditableDraft = {
    cv: {
        contact: Record<string, string>;
        summary: string;
    } & Record<EditableSection, Record<string, string>[]>;
    letter: EditableMessage;
    email: EditableMessage & { subject: string };
};

export function toEditable(content: DraftContent): EditableDraft {
    const { cv, letter, email } = content;
    const section = (name: EditableSection) =>
        cv[name].map((item) => ({
            fact_id: item.fact_id,
            ...Object.fromEntries(
                editableFields[name].map((field) => [
                    field,
                    toFormValue(item[field]),
                ]),
            ),
            ...('lines' in item
                ? {
                      lines: (item.lines as SourcedText[])
                          .map((line) => line.text)
                          .join('\n'),
                  }
                : {}),
        }));
    const message = (from: DraftMessage): EditableMessage => ({
        greeting: from.greeting,
        body: from.paragraphs.map(paragraphText).join('\n\n'),
        closing: from.closing,
        signature: from.signature,
    });

    return {
        cv: {
            contact: Object.fromEntries(
                contactFields.map((field) => [
                    field,
                    toFormValue(cv.contact[field]),
                ]),
            ),
            summary: paragraphText(cv.summary),
            experiences: section('experiences'),
            projects: section('projects'),
            education: section('education'),
            skills: section('skills'),
            languages: section('languages'),
            certifications: section('certifications'),
        },
        letter: message(letter),
        email: { subject: email.subject, ...message(email) },
    };
}

/** How a text of the CV differs from the facts it relies on. */
export type LineMark = 'same' | 'shortened' | 'reworded' | 'unsourced';

/** A text with less than this share of the words of its facts is shorter. */
const SHORTENED_BELOW = 0.7;

export function lineMark(
    line: SourcedText,
    facts: Record<string, DraftFact>,
): LineMark {
    if (line.fact_ids.length === 0) {
        return 'unsourced';
    }

    const source = line.fact_ids
        .map((id) =>
            toFormValue(facts[id]?.data.text ?? facts[id]?.data.description),
        )
        .filter((text) => text !== '')
        .join(' ');
    const written = wordsOf(line.text);
    const original = wordsOf(source);

    if (written.join(' ') === original.join(' ')) {
        return 'same';
    }

    return written.length < original.length * SHORTENED_BELOW
        ? 'shortened'
        : 'reworded';
}

function wordsOf(text: string): string[] {
    return text.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [];
}

/** The facts the AI could use and the CV does not, in the order given. */
export function leftOutFacts({
    content: { cv },
    facts,
}: Pick<Draft, 'content' | 'facts'>): (DraftFact & { id: string })[] {
    const entries = [...cv.experiences, ...cv.projects, ...cv.education];
    const used = new Set([
        ...[
            ...entries,
            ...cv.skills,
            ...cv.languages,
            ...cv.certifications,
            ...cv.links,
        ].map((item) => item.fact_id),
        ...[...cv.summary, ...entries.flatMap((entry) => entry.lines)].flatMap(
            (line) => line.fact_ids,
        ),
    ]);

    return Object.entries(facts)
        .filter(([id, fact]) => fact.kind !== 'contact' && !used.has(id))
        .map(([id, fact]) => ({ id, ...fact }));
}

/** The words of a fact that show what it says. */
export function factText(fact: DraftFact): string {
    const { role, employer, qualification, institution, name, label, text } =
        fact.data;

    return [
        role ?? qualification ?? name ?? label ?? text,
        employer ?? institution,
        fact.data.description,
    ]
        .map(toFormValue)
        .filter((part) => part !== '')
        .join(' · ');
}

/** The parts of the review screen. On a phone they are tabs. */
export const screenParts = ['job', 'cv', 'letter', 'email'] as const;
export type ScreenPart = (typeof screenParts)[number];
