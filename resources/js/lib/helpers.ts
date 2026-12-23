import { aiLabel, aiNames } from './ai.ts';
import type { AiStatuses } from './ai.ts';
import { t } from './i18n.ts';

export type Helper = {
    id: number;
    name: string;
    version: string | null;
    last_seen_at: string | null;
    /** Empty for an older helper, which does not say. */
    ai_status: AiStatuses | null;
};

export type LinkCode = { code: string; expires_at: string };

/** Run from the root of the repository, until there is an installer. */
export const startCommand = 'node helper/src/main.ts';

export function linkCommand(origin: string): string {
    return `${startCommand} link ${origin}`;
}

export const forgetLinkedInCommand = `${startCommand} forget-linkedin`;

/** Whether a computer was linked since these were the known ones. */
export function hasNewHelper(helpers: Helper[], knownIds: number[]): boolean {
    return helpers.some((helper) => !knownIds.includes(helper.id));
}

/** How each AI on this computer is, as it last said. */
export function aiStatusTexts({ ai_status: statuses }: Helper): string[] {
    return aiNames.flatMap((name) => {
        const status = statuses?.[name];

        return status
            ? t('ai.with_status', {
                  ai: aiLabel(name),
                  status: t(`ai.status.${status}`),
              })
            : [];
    });
}
