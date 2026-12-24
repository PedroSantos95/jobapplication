import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { ClaudeCode } from '../../src/ai/claude.ts';
import { Codex } from '../../src/ai/codex.ts';
import type { AiName, AiProvider } from '../../src/ai/provider.ts';
import type { Link, LinkStore } from '../../src/link.ts';
import type { Command } from '../../src/process.ts';

export type Recorded = {
    pid: number;
    args: string[];
    cwd: string;
    files: string[];
    input: string;
    env: string[];
    /** Only Codex gets it in a file. */
    schema?: string | null;
};

/** Tests never write to the Credential Manager under the real name. */
export class MemoryStore implements LinkStore {
    link: Link | null = null;

    read(): Promise<Link | null> {
        return Promise.resolve(this.link);
    }

    write(link: Link): Promise<void> {
        this.link = link;

        return Promise.resolve();
    }

    clear(): Promise<void> {
        this.link = null;

        return Promise.resolve();
    }
}

export const aiNames: AiName[] = ['claude', 'codex'];

export function makeAi(
    name: AiName,
    find: () => Command | null,
    timeoutMs?: number,
): AiProvider {
    return new { claude: ClaudeCode, codex: Codex }[name](find, timeoutMs);
}

/**
 * A fake `claude` or `codex`, and what it was given each time: `runs` has the
 * prompts, and `calls` also the questions about the sign-in.
 */
export function fakeAi(context: TestContext, name: AiName, mode: string) {
    const folder = mkdtempSync(join(tmpdir(), `fake-${name}-`));
    const record = join(folder, 'calls.jsonl');
    const script = fileURLToPath(new URL(`fake-${name}.ts`, import.meta.url));
    const command = {
        file: process.execPath,
        args: [script, mode, record],
    };
    context.after(() => rmSync(folder, { recursive: true, force: true }));

    const calls = (): Recorded[] => {
        try {
            return readFileSync(record, 'utf8')
                .trim()
                .split('\n')
                .map((line) => JSON.parse(line) as Recorded);
        } catch {
            return [];
        }
    };

    return {
        command,
        ai: (timeoutMs?: number) => makeAi(name, () => command, timeoutMs),
        mode: (next: string) => (command.args[1] = next),
        calls,
        runs: () =>
            calls().filter(
                ({ args }) => args[0] !== 'auth' && args[0] !== 'login',
            ),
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
