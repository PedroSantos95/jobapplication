import { stoppedReason } from './applications.ts';
import { isActive } from './helperTasks.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

/** How the helper left the form. It never says what was written. */
export type FormResult = {
    outcome:
        | 'filled'
        | 'captcha'
        | 'account_required'
        | 'job_closed'
        | 'form_not_found';
    service: 'greenhouse' | 'lever' | 'ashby' | null;
    captcha: boolean;
    files: ('cv' | 'letter')[];
    /** The questions come from the page, and may be empty. */
    filled: { question: string; source: 'profile' | 'saved' }[];
    left: { question: string; required: boolean }[];
};

/** As `FillApplicationForm::describe()` gives it. */
export type FormFill = {
    task: Pick<HelperTask, 'id' | 'state' | 'error_code'> | null;
    result: FormResult | null;
};

/** What the person sees now. `open` when the window waits for them. */
export type FillStage = 'start' | 'queued' | 'running' | 'open' | 'failed';

export function fillStage({ task, result }: FormFill): FillStage {
    if (task !== null && isActive(task)) {
        return task.state === 'queued' ? 'queued' : 'running';
    }

    if (result !== null) {
        return ['filled', 'captcha', 'account_required'].includes(
            result.outcome,
        )
            ? 'open'
            : 'failed';
    }

    return fillProblem({ task, result }) === null ? 'start' : 'failed';
}

/** Why there is no form filled in, or null. */
export function fillProblem({ task, result }: FormFill): string | null {
    if (result !== null) {
        return result.outcome === 'filled'
            ? null
            : t(`form_fill.outcome.${result.outcome}`);
    }

    return stoppedReason(task && { ...task, ai_provider: null });
}

/** What was left, the required first, each in the order of the page. */
export function leftToAnswer({ left }: FormResult): FormResult['left'] {
    return [
        ...left.filter(({ required }) => required),
        ...left.filter(({ required }) => !required),
    ];
}
