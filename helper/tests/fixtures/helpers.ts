import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import type { Command } from '../../src/process.ts';

export type Recorded = {
    pid: number;
    args: string[];
    cwd: string;
    files: string[];
    input: string;
    env: string[];
};

const script = fileURLToPath(new URL('fake-claude.ts', import.meta.url));

/** A fake `claude`, and what it was given each time. */
export function fakeClaude(
    context: TestContext,
    mode: string,
): { command: Command; calls: () => Recorded[]; mode: (mode: string) => void } {
    const folder = mkdtempSync(join(tmpdir(), 'fake-claude-'));
    const record = join(folder, 'calls.jsonl');
    const command = {
        file: process.execPath,
        args: [script, mode, record],
    };
    context.after(() => rmSync(folder, { recursive: true, force: true }));

    return {
        command,
        mode: (next) => (command.args[1] = next),
        calls: () => {
            try {
                return readFileSync(record, 'utf8')
                    .trim()
                    .split('\n')
                    .map((line) => JSON.parse(line) as Recorded);
            } catch {
                return [];
            }
        },
    };
}

export async function until(
    condition: () => boolean,
    what: string,
): Promise<void> {
    // Opening a browser is slow on a computer that is busy.
    const end = Date.now() + 60_000;

    while (!condition()) {
        if (Date.now() > end) {
            throw new Error(`Waited too long for: ${what}`);
        }

        await sleep(20);
    }
}

export function isRunning(pid: number): boolean {
    try {
        process.kill(pid, 0);

        return true;
    } catch {
        return false;
    }
}
