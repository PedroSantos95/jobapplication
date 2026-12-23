export type Helper = {
    id: number;
    name: string;
    version: string | null;
    last_seen_at: string | null;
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
