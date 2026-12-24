import { aiLabel, aiNames } from './ai.ts';
import type { AiStatuses } from './ai.ts';
import { t } from './i18n.ts';

export type HelperState = 'online' | 'paused' | 'outdated' | 'offline';

export type Helper = {
    id: number;
    name: string;
    version: string | null;
    last_seen_at: string | null;
    state: HelperState;
    /** Only when this one is older. */
    newer_version: string | null;
    /** Empty for an older helper, which does not say. */
    ai_status: AiStatuses | null;
};

export type LinkCode = { code: string; expires_at: string };

/** Whether a computer was linked since these were the known ones. */
export function hasNewHelper(helpers: Helper[], knownIds: number[]): boolean {
    return helpers.some((helper) => !knownIds.includes(helper.id));
}

/** What to say about the version of a helper, when there is something. */
export function versionNotice(
    helper: Pick<Helper, 'state' | 'newer_version'>,
): string | null {
    if (helper.newer_version === null) {
        return null;
    }

    return t(
        helper.state === 'outdated'
            ? 'helpers.outdated_notice'
            : 'helpers.newer_notice',
        { version: helper.newer_version },
    );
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
