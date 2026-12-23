import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { delimiter, isAbsolute, join } from 'node:path';

/** What the adapters of the AI programs share. */
export const RUN_TIMEOUT_MS = 5 * 60_000;
export const STATUS_TIMEOUT_MS = 30_000;

export function parseJson<T extends object>(text: string): T | null {
    try {
        const value: unknown = JSON.parse(text);

        return typeof value === 'object' &&
            value !== null &&
            !Array.isArray(value)
            ? (value as T)
            : null;
    } catch {
        return null;
    }
}

export async function inEmptyFolder<T>(
    work: (path: string) => Promise<T>,
): Promise<T> {
    const path = await mkdtemp(join(tmpdir(), 'candidaturas-helper-'));

    try {
        return await work(path);
    } finally {
        // Windows may hold the folder for a moment after the program ends.
        await rm(path, {
            recursive: true,
            force: true,
            maxRetries: 10,
            retryDelay: 100,
        }).catch(() => undefined);
    }
}

/** The environment without what matches, except the names to keep. */
export function environmentWithout(
    pattern: RegExp,
    kept: string[],
    env: NodeJS.ProcessEnv,
): NodeJS.ProcessEnv {
    return Object.fromEntries(
        Object.entries(env).filter(
            ([name]) =>
                kept.includes(name.toUpperCase()) || !pattern.test(name),
        ),
    );
}

/** Never the current folder, where anyone could have put a program. */
export function pathFolders(env: NodeJS.ProcessEnv): string[] {
    return (env['PATH'] ?? env['Path'] ?? '')
        .split(delimiter)
        .filter((folder) => isAbsolute(folder));
}
