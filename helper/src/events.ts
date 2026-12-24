import { appendFile, readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

const KEPT = 500;

/**
 * What happened lately, for the diagnostics file. It only gets texts of our
 * own, with task IDs and codes. It never fails: work goes on without it.
 */
export class Events {
    private readonly file: string;
    private last: Promise<void>;

    constructor(folder: string) {
        this.file = join(folder, 'events.log');
        this.last = this.trim();
    }

    add(text: string): Promise<void> {
        const line = `${new Date().toISOString()} ${text}\n`;
        this.last = this.last
            .then(() => appendFile(this.file, line))
            .catch(() => undefined);

        return this.last;
    }

    async read(): Promise<string[]> {
        await this.last;
        const text = await readFile(this.file, 'utf8').catch(() => '');

        return text.split('\n').filter(Boolean).slice(-KEPT);
    }

    private async trim(): Promise<void> {
        try {
            const lines = (await readFile(this.file, 'utf8')).split('\n');

            if (lines.length > KEPT * 2) {
                await writeFile(this.file, lines.slice(-KEPT).join('\n'));
            }
        } catch {
            // There is none yet.
        }
    }
}

/**
 * An unexpected error without its message, which could quote a task, and
 * without folders, which name the person: only its kind and where in our own
 * code it happened.
 */
export function describeError(error: unknown): string {
    if (!(error instanceof Error)) {
        return 'unknown';
    }

    const { code } = error as { code?: unknown };
    const frames = [
        ...(error.stack ?? '').matchAll(
            /^\s+at .*[\\/]src[\\/]((?:[\w-]+[\\/])*[\w-]+\.ts:\d+)/gm,
        ),
    ].map(([, place]) => place!.replaceAll('\\', '/'));

    return [
        error.constructor.name,
        ...(typeof code === 'string' && /^[A-Z][A-Z0-9_]*$/.test(code)
            ? [code]
            : []),
        ...frames.slice(0, 8),
    ].join(' ');
}
