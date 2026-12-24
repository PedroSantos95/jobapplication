import { t } from './i18n.ts';

/** As `AiProvider` and `AiStatus` in PHP. */
export const aiNames = ['claude', 'codex'] as const;
export type AiName = (typeof aiNames)[number];
export type AiStatus = 'ready' | 'paused' | 'signed_out' | 'missing';

/** Without a status when no computer spoke of that AI. */
export type AiStatuses = Partial<Record<AiName, AiStatus | null>>;

export type AiChoice = { default: AiName; statuses: AiStatuses };

/** What a task says about its AI. Without one, it needs none. */
export type TaskAi = {
    ai_provider: AiName | null;
    ai_model: string | null;
    waits_for_ai: boolean;
    /** Ready to do the task instead, if the person wants. */
    other_ai: AiName | null;
    /** When it goes on, after the plan reached its limit. */
    resumes_at: string | null;
    /** Nobody knows when the limit resets. It is only the next try. */
    resume_is_guess: boolean;
};

export function aiLabel(name: AiName): string {
    return t(`ai.name.${name}`);
}

/** The words that the texts about a problem need. */
export function aiWords(name: AiName): Record<string, string> {
    return {
        ai: aiLabel(name),
        plan: t(`ai.plan.${name}`),
    };
}

/**
 * The AIs to choose from: what the person has, and what they chose even when
 * it is gone, so the choice never changes by itself.
 */
export function aiOptions(
    { default: chosen, statuses }: AiChoice,
    all = false,
): { value: AiName; label: string }[] {
    return aiNames
        .filter(
            (name) =>
                all ||
                name === chosen ||
                !['missing', undefined, null].includes(statuses[name]),
        )
        .map((name) => ({ value: name, label: withStatus(name, statuses) }));
}

function withStatus(name: AiName, statuses: AiStatuses): string {
    const status = statuses[name];

    return status
        ? t('ai.option', {
              ai: aiLabel(name),
              status: t(`ai.status.${status}`),
          })
        : aiLabel(name);
}

/** Why a request with this AI would wait, or null when it would not. */
export function aiNotice(name: AiName, statuses: AiStatuses): string | null {
    if ([undefined, null, 'ready'].includes(statuses[name])) {
        return null;
    }

    const other = aiNames.find((item) => statuses[item] === 'ready');

    return [
        t('ai.not_ready', { ai: aiLabel(name) }),
        ...(other ? [t('ai.try_other', { other: aiLabel(other) })] : []),
    ].join(' ');
}
