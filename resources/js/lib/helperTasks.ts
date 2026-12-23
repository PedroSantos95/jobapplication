import messages from '../../../lang/pt_PT.json' with { type: 'json' };
import { t } from './i18n.ts';
import type { TranslationKey } from './i18n.ts';

export type HelperTaskState =
    | 'queued'
    | 'running'
    | 'waiting_for_user'
    | 'succeeded'
    | 'failed'
    | 'cancelled';

export type HelperTask = {
    id: string;
    type: string;
    state: HelperTaskState;
    error_code: string | null;
    attempts: number;
    max_attempts: number;
    created_at: string;
    finished_at: string | null;
    may_have_submitted: boolean;
    can_retry: boolean;
    can_cancel: boolean;
};

export function taskName(type: string): string {
    return translated('helper_tasks.type', type);
}

/** Helpers send codes. One this app does not know gets a general message. */
export function taskError(code: string): string {
    return translated('helper_tasks.error', code);
}

/** Whether the task can change without the person doing anything. */
export function isActive(task: Pick<HelperTask, 'state'>): boolean {
    return task.state === 'queued' || task.state === 'running';
}

function translated(
    prefix: 'helper_tasks.type' | 'helper_tasks.error',
    name: string,
): string {
    const key = `${prefix}.${name}`;

    return t(
        Object.hasOwn(messages, key)
            ? (key as TranslationKey)
            : `${prefix}.other`,
    );
}
