import { mkdir } from 'node:fs/promises';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { installation } from './installation.ts';
import { runProgram } from './process.ts';

/** Where the helper keeps files: browser profiles, screenshots and notes. */
export function dataFolder(env: NodeJS.ProcessEnv = process.env): string {
    return join(
        env['LOCALAPPDATA'] ?? join(homedir(), 'AppData', 'Local'),
        installation.id,
    );
}

/**
 * Create a folder that only the current person can open, and everything put
 * in it later. Rejects when that cannot be guaranteed.
 */
export async function makePrivateFolder(folder: string): Promise<void> {
    await mkdir(folder, { recursive: true, mode: 0o700 });

    if (process.platform !== 'win32') {
        return;
    }

    const user = await system('whoami.exe', ['/user', '/fo', 'csv', '/nh']);
    const sid = /S-1-[\d-]+/.exec(user)?.[0];

    if (sid === undefined) {
        throw new Error('The current Windows user is unknown.');
    }

    await system('icacls.exe', [
        folder,
        '/inheritance:r',
        '/grant:r',
        `*${sid}:(OI)(CI)F`,
    ]);
}

async function system(program: string, args: string[]): Promise<string> {
    const windows = process.env['SystemRoot'] ?? 'C:\\Windows';
    const { end, code, stdout } = await runProgram(
        { file: join(windows, 'System32', program), args: [] },
        args,
        { cwd: windows, env: process.env, timeoutMs: 15_000 },
    );

    if (end !== 'exit' || code !== 0) {
        throw new Error(`${program} failed.`);
    }

    return stdout;
}
