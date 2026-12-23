import messages from '../../../lang/pt_PT.json' with { type: 'json' };
import { aiLabel, aiWords } from './ai.ts';
import type { AiName, TaskAi } from './ai.ts';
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
} & TaskAi;

export function taskName(type: string): string {
    return translated('helper_tasks.type', type);
}

/**
 * Helpers send codes. One this app does not know gets a general message. A
 * task without an AI has none of the codes that name it.
 */
export function taskError(code: string, ai: AiName | null = null): string {
    return translated('helper_tasks.error', code, aiWords(ai ?? 'claude'));
}

/** Which AI a task uses, and the model once it answered. */
export function taskAi(
    task: Pick<HelperTask, 'state' | 'ai_provider' | 'ai_model'>,
): string | null {
    if (task.ai_provider === null) {
        return null;
    }

    const ai = aiLabel(task.ai_provider);

    if (task.state !== 'succeeded') {
        return ai;
    }

    return task.ai_model === null
        ? t('ai.answered', { ai })
        : t('ai.answered_model', { ai, model: task.ai_model });
}

/** Whether the task can change without the person doing anything. */
export function isActive(task: Pick<HelperTask, 'state'>): boolean {
    return task.state === 'queued' || task.state === 'running';
}

function translated(
    prefix: 'helper_tasks.type' | 'helper_tasks.error',
    name: string,
    replacements: Record<string, string> = {},
): string {
    const key = `${prefix}.${name}`;

    return t(
        Object.hasOwn(messages, key)
            ? (key as TranslationKey)
            : `${prefix}.other`,
        replacements,
    );
}
