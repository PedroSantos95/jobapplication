import { writeFile } from 'node:fs/promises';
import { release } from 'node:os';
import type { Events } from './events.ts';
import { helperVersion } from './index.ts';
import type { WorkerStatus } from './worker.ts';

/**
 * A file the person can send to whoever helps them. Every field is chosen
 * here: no token, address, name of a person or computer, folder, task input
 * or answer.
 */
export async function writeDiagnostics(
    file: string,
    about: {
        state: string;
        linked: boolean;
        browser: boolean;
        status: WorkerStatus | null;
        events: Events;
    },
): Promise<void> {
    const { status } = about;

    await writeFile(
        file,
        `${JSON.stringify(
            {
                created_at: new Date().toISOString(),
                helper: helperVersion,
                latest: status?.latestVersion ?? null,
                node: process.version,
                windows: release(),
                processor: process.arch,
                state: about.state,
                linked: about.linked,
                online: status?.online ?? null,
                outdated: status?.outdated ?? false,
                ai: status?.ai ?? {},
                browser_installed: about.browser,
                events: await about.events.read(),
            },
            null,
            4,
        )}\n`,
    );
}
