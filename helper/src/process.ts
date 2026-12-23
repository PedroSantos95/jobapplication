import { spawn } from 'node:child_process';
import type { ChildProcess } from 'node:child_process';

export type Command = { file: string; args: string[] };

export type Outcome = {
    /** Only `exit` means the program ended by itself. */
    end: 'exit' | 'timeout' | 'aborted' | 'not_started';
    code: number | null;
    stdout: string;
    stderr: string;
};

export type RunOptions = {
    cwd: string;
    env: NodeJS.ProcessEnv;
    input?: string;
    signal?: AbortSignal;
    timeoutMs?: number;

    /** Let the program use this terminal instead of reading what it says. */
    inTerminal?: boolean;
};

const MAX_OUTPUT_BYTES = 10 * 1024 * 1024;

/**
 * Run a program without a shell and wait until it has ended, also when it is
 * stopped by the signal, the time limit or too much output.
 */
export function runProgram(
    command: Command,
    args: string[],
    options: RunOptions,
): Promise<Outcome> {
    const { signal, timeoutMs, inTerminal = false } = options;

    return new Promise((resolve) => {
        if (signal?.aborted) {
            resolve({ end: 'aborted', code: null, stdout: '', stderr: '' });

            return;
        }

        const child = spawn(command.file, [...command.args, ...args], {
            cwd: options.cwd,
            env: options.env,
            stdio: inTerminal ? 'inherit' : 'pipe',
        });
        const output = { stdout: [] as Buffer[], stderr: [] as Buffer[] };
        let size = 0;
        let end: Outcome['end'] = 'exit';

        const stop = (reason: 'timeout' | 'aborted' | 'exit') => {
            end = reason;
            void killTree(child);
        };
        const onAbort = () => stop('aborted');
        const timer = timeoutMs && setTimeout(() => stop('timeout'), timeoutMs);
        const finish = (code: number | null) => {
            clearTimeout(timer);
            signal?.removeEventListener('abort', onAbort);
            resolve({
                end,
                code,
                stdout: Buffer.concat(output.stdout).toString('utf8'),
                stderr: Buffer.concat(output.stderr).toString('utf8'),
            });
        };

        signal?.addEventListener('abort', onAbort, { once: true });

        for (const name of ['stdout', 'stderr'] as const) {
            child[name]?.on('data', (chunk: Buffer) => {
                size += chunk.length;

                if (size <= MAX_OUTPUT_BYTES) {
                    output[name].push(chunk);
                } else if (end === 'exit') {
                    stop('exit');
                }
            });
        }

        child.once('error', () => {
            if (child.pid === undefined) {
                end = 'not_started';
                finish(null);
            }
        });
        child.once('close', finish);

        // The program may end before it reads everything.
        child.stdin?.on('error', () => undefined);
        child.stdin?.end(options.input ?? '');
    });
}

/** On Windows, ending a program leaves the ones it started running. */
async function killTree(child: ChildProcess): Promise<void> {
    if (process.platform === 'win32' && child.pid !== undefined) {
        await new Promise<void>((resolve) => {
            spawn('taskkill', ['/pid', String(child.pid), '/t', '/f'], {
                stdio: 'ignore',
                windowsHide: true,
            })
                .once('error', () => resolve())
                .once('close', () => resolve());
        });
    }

    child.kill('SIGKILL');
}
