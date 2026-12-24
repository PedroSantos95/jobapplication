import { rm } from 'node:fs/promises';
import { createInterface } from 'node:readline/promises';
import { ClaudeCode } from './ai/claude.ts';
import { Codex } from './ai/codex.ts';
import { aiPrograms } from './ai/provider.ts';
import type { AiProvider } from './ai/provider.ts';
import { ForbiddenError, HelperApi, UnlinkedError } from './api.ts';
import { Browsers } from './browser/browser.ts';
import { Screenshots } from './browser/screenshots.ts';
import { browserTasks } from './browser/tasks.ts';
import { describeError, Events } from './events.ts';
import { dataFolder, makePrivateFolder } from './folder.ts';
import { Host } from './host.ts';
import { helperVersion } from './index.ts';
import { WindowsLinkStore } from './link.ts';
import type { LinkStore } from './link.ts';
import { LinkedInReports } from './linkedin/reports.ts';
import { linkWithCode } from './linking.ts';
import { takeLock } from './lock.ts';
import { logLine, t } from './text.ts';
import { Worker } from './worker.ts';
import type { KnownAi } from './worker.ts';

/** The program with the icon tells it apart from a crash. */
const ALREADY_RUNNING = 3;

export async function link(
    store: LinkStore,
    address: string | undefined,
    askCode: () => Promise<string>,
): Promise<number> {
    const problem = await linkWithCode(store, address ?? '', askCode);

    if (problem !== null) {
        console.error(problem);

        return 1;
    }

    console.log(t('link.done'));

    return 0;
}

export async function start(
    store: LinkStore,
    providers: AiProvider[],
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

    const ais = await prepareAis(providers, askYes);

    if (!ais.some(({ status }) => status === 'ready')) {
        return 1;
    }

    console.log(t('start.ready', { server: saved.server }));

    try {
        await new Worker(
            new HelperApi(saved, helperVersion),
            ais,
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

/**
 * Say how each AI is. One is enough, so the program's own sign-in is only
 * offered while there is none.
 */
async function prepareAis(
    providers: AiProvider[],
    askYes: ((question: string) => Promise<boolean>) | null,
): Promise<KnownAi[]> {
    const ais = await Promise.all(
        providers.map(async (provider) => ({
            provider,
            status: await provider.status(),
        })),
    );
    const isReady = () => ais.some(({ status }) => status === 'ready');

    for (const { provider, status } of ais) {
        console.log(t(`ai.${status}`, aiPrograms[provider.name]));
    }

    for (const ai of ais) {
        if (
            !isReady() &&
            ai.status === 'signed_out' &&
            askYes !== null &&
            (await askYes(t('ai.sign_in', aiPrograms[ai.provider.name])))
        ) {
            await ai.provider.signIn();
            ai.status = await ai.provider.status();
        }
    }

    if (!isReady()) {
        console.error(t('ai.none'));
    }

    return ais;
}

/**
 * Delete what the helper keeps on this computer: its token, browser profiles,
 * pictures and notes. The uninstaller runs it after asking the person.
 */
export async function removeData(
    store: LinkStore,
    folder: string,
): Promise<number> {
    try {
        await store.clear();
        await rm(folder, {
            recursive: true,
            force: true,
            maxRetries: 10,
            retryDelay: 300,
        });
    } catch {
        console.error(t('remove_data.failed'));

        return 1;
    }

    console.log(t('remove_data.done'));

    return 0;
}

/**
 * Work for the program with the icon, which reads the standard output and
 * writes to the standard input. When that program ends, so does this.
 */
async function serve(
    store: LinkStore,
    providers: AiProvider[],
    folder: string,
): Promise<number> {
    await makePrivateFolder(folder);
    const events = new Events(folder);

    try {
        await new Host({
            store,
            providers,
            browser: {
                browsers: new Browsers(folder),
                reports: new LinkedInReports(folder),
                screenshots: new Screenshots(folder),
                tasks: browserTasks,
            },
            events,
            send: (message) =>
                process.stdout.write(`${JSON.stringify(message)}\n`),
        }).run(createInterface({ input: process.stdin }));
    } catch (error) {
        await events.add(`error ${describeError(error)}`);

        return 1;
    }

    return 0;
}

async function signIn(
    providers: AiProvider[],
    name: string | undefined,
): Promise<number> {
    const provider = providers.find((ai) => ai.name === name);

    if (provider === undefined) {
        console.log(t('usage'));

        return 1;
    }

    const program = aiPrograms[provider.name];
    console.log(t('sign_in.start', program));
    await provider.signIn();
    const status = await provider.status();
    console.log(t(`ai.${status}`, program));

    // Otherwise the window closes before anyone reads it.
    if (status !== 'ready' && process.stdin.isTTY) {
        await ask(t('sign_in.close'));
    }

    return status === 'ready' ? 0 : 1;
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
    if (
        ![
            'link',
            'start',
            'serve',
            'sign-in',
            'forget-linkedin',
            'remove-data',
        ].includes(command)
    ) {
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

    const providers = [new ClaudeCode(), new Codex()];

    if (command === 'sign-in') {
        return signIn(providers, args[0]);
    }

    // From here on two copies would get in each other's way.
    if ((await takeLock()) === null) {
        console.error(t('start.already_running'));

        return ALREADY_RUNNING;
    }

    const folder = dataFolder();

    if (command === 'remove-data') {
        if (args[0] === '--yes') {
            return removeData(store, folder);
        }

        console.log(t('remove_data.confirm'));

        return 1;
    }

    if (command === 'serve') {
        return serve(store, providers, folder);
    }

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
        providers,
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

    // Idle connections would keep it for seconds, and Windows gives few when
    // it shuts down.
    if (process.argv[2] === 'serve') {
        process.exit();
    }
}
