import { hostname } from 'node:os';
import { createInterface } from 'node:readline/promises';
import { AddressError, parseServerAddress } from './address.ts';
import { ClaudeCode } from './ai/claude.ts';
import type { AiProvider } from './ai/provider.ts';
import {
    ForbiddenError,
    HelperApi,
    InvalidCodeError,
    linkComputer,
    UnlinkedError,
} from './api.ts';
import { Browsers } from './browser/browser.ts';
import { Screenshots } from './browser/screenshots.ts';
import { browserTasks } from './browser/tasks.ts';
import { dataFolder } from './folder.ts';
import { helperVersion } from './index.ts';
import { WindowsLinkStore } from './link.ts';
import type { LinkStore } from './link.ts';
import { LinkedInReports } from './linkedin/reports.ts';
import { logLine, t } from './text.ts';
import { Worker } from './worker.ts';

export async function link(
    store: LinkStore,
    address: string | undefined,
    askCode: () => Promise<string>,
): Promise<number> {
    let server: string;

    try {
        server = parseServerAddress(address ?? '');
    } catch (error) {
        console.error(
            t(
                error instanceof AddressError && error.reason === 'insecure'
                    ? 'address.insecure'
                    : 'address.invalid',
            ),
        );

        return 1;
    }

    try {
        await store.write(
            await linkComputer(server, {
                code: (await askCode()).trim().slice(0, 32) || '-',
                name: hostname().slice(0, 100) || 'Windows',
                version: helperVersion,
            }),
        );
    } catch (error) {
        console.error(
            error instanceof InvalidCodeError
                ? t('link.invalid_code')
                : error instanceof ForbiddenError
                  ? t('link.forbidden')
                  : t('link.failed', { server }),
        );

        return 1;
    }

    console.log(t('link.done'));

    return 0;
}

export async function start(
    store: LinkStore,
    ai: AiProvider,
    signal: AbortSignal,
    askYes: ((question: string) => Promise<boolean>) | null,
    timing?: ConstructorParameters<typeof Worker>[4],
    browser?: ConstructorParameters<typeof Worker>[5],
): Promise<number> {
    const saved = await store.read();

    if (saved === null) {
        console.error(t('start.not_linked'));

        return 1;
    }

    if (!(await prepareAi(ai, askYes))) {
        return 1;
    }

    console.log(t('start.ready', { server: saved.server }));

    try {
        await new Worker(
            new HelperApi(saved, helperVersion),
            ai,
            signal,
            (message) => console.log(logLine(message)),
            timing,
            browser,
        ).run();
    } catch (error) {
        if (error instanceof ForbiddenError) {
            console.error(t('start.forbidden'));

            return 1;
        }

        if (!(error instanceof UnlinkedError)) {
            throw error;
        }

        // Unless it was linked again meanwhile, in another window.
        if ((await store.read())?.token === saved.token) {
            await store.clear();
        }

        console.error(t('start.unlinked'));

        return 1;
    }

    console.log(t('start.stopped'));

    return 0;
}

/**
 * Delete the LinkedIn session of this computer. It works without a link and
 * with LinkedIn switched off. The web app hears about it when it can.
 */
export async function forgetLinkedIn(
    store: LinkStore,
    browsers: Pick<Browsers, 'forget'>,
    reports: LinkedInReports,
): Promise<number> {
    try {
        await browsers.forget('linkedin');
    } catch {
        console.error(t('forget_linkedin.failed'));

        return 1;
    }

    await reports.add('session_removed');
    console.log(t('forget_linkedin.done'));

    const saved = await store.read();

    if (saved !== null) {
        // Otherwise the helper tells it when it next starts.
        await reports
            .deliver(new HelperApi(saved, helperVersion))
            .catch(() => undefined);
    }

    return 0;
}

/** Explain what is missing, and offer Claude Code's own sign-in. */
async function prepareAi(
    ai: AiProvider,
    askYes: ((question: string) => Promise<boolean>) | null,
): Promise<boolean> {
    let status = await ai.status();

    if (status === 'signed_out') {
        console.error(t('claude.signed_out'));

        if (askYes !== null && (await askYes(t('claude.sign_in')))) {
            await ai.signIn();
            status = await ai.status();
        }

        if (status === 'signed_out') {
            console.error(t('claude.sign_in_later'));
        }
    }

    if (status === 'missing') {
        console.error(t('claude.missing'));
    }

    return status === 'ready';
}

async function ask(question: string): Promise<string> {
    const terminal = createInterface({
        input: process.stdin,
        output: process.stdout,
    });
    terminal.once('SIGINT', () => process.exit(130));

    try {
        return await terminal.question(question);
    } finally {
        terminal.close();
    }
}

async function main([command = 'start', ...args]: string[]): Promise<number> {
    if (!['link', 'start', 'forget-linkedin'].includes(command)) {
        console.log(t('usage'));

        return command === 'help' ? 0 : 1;
    }

    if (process.platform !== 'win32') {
        console.error(t('store.unsupported'));

        return 1;
    }

    const store = new WindowsLinkStore();

    if (command === 'link') {
        return link(store, args[0], async () => {
            return args[1] ?? ask(t('link.code'));
        });
    }

    const folder = dataFolder();
    const browsers = new Browsers(folder);
    const reports = new LinkedInReports(folder);

    if (command === 'forget-linkedin') {
        return forgetLinkedIn(store, browsers, reports);
    }

    const stopping = new AbortController();

    // SIGHUP is the window closing, SIGBREAK is Ctrl+Break.
    for (const name of ['SIGINT', 'SIGTERM', 'SIGHUP', 'SIGBREAK'] as const) {
        process.on(name, () => {
            if (!stopping.signal.aborted) {
                console.log(t('start.stopping'));
                stopping.abort();
            }
        });
    }

    return start(
        store,
        new ClaudeCode(),
        stopping.signal,
        process.stdin.isTTY
            ? async (question) => /^s/i.test((await ask(question)).trim())
            : null,
        undefined,
        {
            browsers,
            reports,
            screenshots: new Screenshots(folder),
            tasks: browserTasks,
        },
    );
}

if (import.meta.main) {
    process.exitCode = await main(process.argv.slice(2));
}
