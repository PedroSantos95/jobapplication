import { isActive } from './helperTasks.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

type QuestionKind = 'text' | 'number' | 'choice' | 'multiple' | 'agreement';

/** What only the person can answer. The texts come from the page. */
export type FormQuestion = {
    question: string;
    kind: QuestionKind;
    options: string[];
    required: boolean;
    max_length: number | null;
    /** What the page already had there. Nobody confirmed it. */
    suggestion: string[];
    /** The page did not accept the last answer. */
    refused: boolean;
};

export type FormAnswer = {
    question: string;
    kind: QuestionKind;
    values: string[];
    source: 'profile' | 'preferences' | 'answered' | 'saved' | 'blank';
};

export type FilledForm = { files: ('cv' | 'letter')[]; fields: FormAnswer[] };

/** What went, or may have gone, in the form. */
export type SubmittedForm = {
    form: FilledForm | null;
    at: string;
    version: number;
};

/** As `SubmitOnLinkedIn::describe()` gives it. */
export type LinkedInSubmission = {
    available: boolean;
    visit: Pick<HelperTask, 'id' | 'state' | 'error_code'> | null;
    outcome:
        | 'sent'
        | 'review'
        | 'questions'
        | 'job_closed'
        | 'already_applied'
        | 'no_easy_apply'
        | 'unsupported_form'
        | null;
    questions: FormQuestion[];
    form: FilledForm | null;
    form_hash: string | null;
    limit: { per_day: number; used: number };
    send_without_review: boolean;
};

/** What the person sees and can do now. */
export type Stage = 'start' | 'queued' | 'running' | 'questions' | 'review';

export function stageOf({
    form,
    outcome,
    visit,
}: Pick<LinkedInSubmission, 'form' | 'outcome' | 'visit'>): Stage {
    if (visit !== null && isActive(visit)) {
        return visit.state === 'queued' ? 'queued' : 'running';
    }

    if (outcome === 'questions') {
        return 'questions';
    }

    // The form changed after they confirmed it, so they read the new one.
    return form !== null &&
        (outcome === 'review' || visit?.error_code === 'form_changed')
        ? 'review'
        : 'start';
}

/** What is typed for one question, before it is sent. */
export type AnswerDraft = {
    text: string;
    /** The position of the option, because options are any text. */
    option: string;
    options: boolean[];
    agreed: boolean;
    save: boolean;
};

/** Empty, because nothing the page suggests is taken for an answer. */
export function emptyAnswer({ options }: FormQuestion): AnswerDraft {
    return {
        text: '',
        option: '',
        options: options.map(() => false),
        agreed: false,
        save: false,
    };
}

export function answerValues(
    { kind, options }: FormQuestion,
    draft: AnswerDraft,
): string[] {
    switch (kind) {
        case 'choice':
            return options.filter((_, index) => String(index) === draft.option);
        case 'multiple':
            return options.filter((_, index) => draft.options[index]);
        case 'agreement':
            return draft.agreed ? ['yes'] : [];
        case 'number': {
            const number = draft.text.trim().replace(',', '.');

            return number === '' ? [] : [number];
        }
        default:
            return draft.text.trim() === '' ? [] : [draft.text.trim()];
    }
}

/** An answer as one reads it. */
export function answerText({
    kind,
    values,
}: Pick<FormAnswer, 'kind' | 'values'>): string {
    if (kind === 'agreement') {
        return t(
            values.length > 0
                ? 'linkedin_apply.ticked'
                : 'linkedin_apply.not_ticked',
        );
    }

    return values.length === 0 ? t('linkedin_apply.blank') : values.join(', ');
}
