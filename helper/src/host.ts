import { aiPrograms } from './ai/provider.ts';
import type { AiName, AiProvider } from './ai/provider.ts';
import { ForbiddenError, HelperApi, UnlinkedError } from './api.ts';
import type { AiReport } from './api.ts';
import type { Browsers } from './browser/browser.ts';
import type { BrowserTools } from './browser/tasks.ts';
import { writeDiagnostics } from './diagnostics.ts';
import type { Events } from './events.ts';
import { forgetAccount } from './forget.ts';
import { helperVersion } from './index.ts';
import type { Link, LinkStore } from './link.ts';
import type { LinkedInReports } from './linkedin/reports.ts';
import { linkWithCode } from './linking.ts';
import { t } from './text.ts';
import { defaultTiming, Worker } from './worker.ts';
import type { WorkerStatus } from './worker.ts';

export type HostState =
    | 'connected'
    | 'working'
    | 'paused'
    | 'attention'
    | 'offline';

/** What the program with the icon sends, one JSON object a line. */
export type HostCommand =
    | { command: 'link'; server: string; code: string }
    | { command: 'pause' | 'resume' | 'check' | 'wake' | 'stop' }
    | { command: 'forget-linkedin' }
    | { command: 'diagnostics'; file: string };

/** What it gets back, also one a line. It only shows the texts. */
export type HostMessage =
    | {
          type: 'status';
          state: HostState;
          text: string;
          linked: boolean;
          server: string | null;
          paused: boolean;
          update: string | null;
          ais: {
              name: AiName;
              status: AiReport[AiName];
              text: string;
              install: string;
          }[];
      }
    | { type: 'answer'; command: string; ok: boolean; text: string };

type Options = {
    store: LinkStore;
    providers: AiProvider[];
    browser: Omit<BrowserTools, 'browsers'> & {
        browsers: Browsers;
        reports: LinkedInReports;
    };
    events: Events;
    send: (message: HostMessage) => void;
    timing?: typeof defaultTiming;
};

/** Why it is not at work, when the web app no longer wants it. */
type Refusal = 'unlinked' | 'forbidden' | null;

/**
 * The helper without a terminal. The program with the icon starts it, sends
 * it what the person chose and shows what it says.
 */
export class Host {
    private readonly options: Options;
    private readonly stopping = new AbortController();
    private link: Link | null = null;
    private refusal: Refusal = null;

    /** An ended link whose browser profiles could not be deleted yet. */
    private left: Link | null = null;
    private worker: Worker | null = null;
    private status: WorkerStatus | null = null;
    private paused = false;
    private changed = new AbortController();
    private lastSent = '';

    constructor(options: Options) {
        this.options = options;
    }

    /** Works until the commands end or ask it to stop. */
    async run(commands: AsyncIterable<string>): Promise<void> {
        const { events } = this.options;
        await events.add(`version ${helperVersion}`);
        const listening = this.listen(commands).finally(() => this.stop());

        try {
            await this.work();
        } finally {
            this.stop();
        }

        await listening;
        await events.add('stopped');
    }

    private stop(): void {
        this.stopping.abort();
        this.changed.abort();
    }

    private async listen(commands: AsyncIterable<string>): Promise<void> {
        for await (const line of commands) {
            let command: HostCommand;

            try {
                command = JSON.parse(line) as HostCommand;
            } catch {
                continue;
            }

            if (command.command === 'stop') {
                return;
            }

            // Not awaited, so that a slow one does not hold back the stop.
            void this.obey(command);
        }
    }

    private async obey(command: HostCommand): Promise<void> {
        switch (command.command) {
            case 'link':
                return this.answer(command.command, () =>
                    this.linkWith(command.server, command.code),
                );
            case 'pause':
            case 'resume':
                this.paused = command.command === 'pause';
                this.worker?.setPaused(this.paused);
                this.tell();

                return;
            case 'check':
                this.worker?.recheck();
                this.changed.abort();

                return;
            case 'wake':
                this.worker?.wake();

                return;
            case 'forget-linkedin':
                return this.answer(command.command, () =>
                    this.forgetLinkedIn(),
                );
            case 'diagnostics':
                return this.answer(command.command, async () => {
                    await writeDiagnostics(command.file, {
                        state: this.state(),
                        linked: this.link !== null,
                        browser: this.options.browser.browsers.isInstalled(),
                        status: this.status,
                        events: this.options.events,
                    });

                    return { ok: true, text: t('host.diagnostics_done') };
                });
        }
    }

    /** Every request of the person gets an answer, also when it goes wrong. */
    private async answer(
        command: string,
        work: () => Promise<{ ok: boolean; text: string }>,
    ): Promise<void> {
        const answer = await work().catch(() => ({
            ok: false,
            text: t('host.failed'),
        }));
        this.options.send({ type: 'answer', command, ...answer });
    }

    private async linkWith(
        server: string,
        code: string,
    ): Promise<{ ok: boolean; text: string }> {
        if (this.link !== null && this.refusal === null) {
            return { ok: false, text: t('host.already_linked') };
        }

        // Otherwise the next account would get the sessions of this one.
        if (this.left !== null && !(await this.forget(this.left))) {
            return { ok: false, text: t('start.unlinked_left') };
        }

        const problem = await linkWithCode(this.options.store, server, () =>
            Promise.resolve(code),
        );

        if (problem === null) {
            this.changed.abort();
        }

        return { ok: problem === null, text: problem ?? t('host.linked') };
    }

    private async forgetLinkedIn(): Promise<{ ok: boolean; text: string }> {
        const { browsers, reports } = this.options.browser;

        if (this.status?.working) {
            return { ok: false, text: t('host.busy') };
        }

        const forget = async () => {
            await browsers.forget('linkedin');
            await reports.add('session_removed');
        };

        try {
            // The worker tells the web app at its next turn.
            await (this.worker === null
                ? forget()
                : this.worker.between(forget));
        } catch {
            return { ok: false, text: t('forget_linkedin.failed') };
        }

        return { ok: true, text: t('forget_linkedin.done') };
    }

    private async work(): Promise<void> {
        const { store } = this.options;

        while (!this.stopping.signal.aborted) {
            this.changed = new AbortController();
            const changed = this.changed.signal;
            this.link = await store.read();
            this.tell();

            if (this.link !== null) {
                await this.workFor(this.link);
            }

            if (!this.stopping.signal.aborted && !changed.aborted) {
                await new Promise((resolve) =>
                    changed.addEventListener('abort', resolve, { once: true }),
                );
            }
        }
    }

    /** Until the helper stops or the web app refuses it. */
    private async workFor(link: Link): Promise<void> {
        const { providers, browser, events, timing } = this.options;
        const ais = await Promise.all(
            providers.map(async (provider) => ({
                provider,
                status: await provider.status(),
            })),
        );
        this.refusal = null;
        const worker = new Worker(
            new HelperApi(link, helperVersion),
            ais,
            this.stopping.signal,
            (message) => void events.add(message),
            timing,
            browser,
            (status) => {
                this.status = status;
                this.tell();
            },
        );
        this.worker = worker;
        worker.setPaused(this.paused);

        try {
            await worker.run();
        } catch (error) {
            if (error instanceof ForbiddenError) {
                this.refusal = 'forbidden';
            } else if (error instanceof UnlinkedError) {
                this.refusal = 'unlinked';
                await this.forget(link);
                this.link = null;
            } else {
                throw error;
            }

            await events.add(this.refusalText(this.refusal));
        } finally {
            this.worker = null;
            this.status = null;
        }

        this.tell();
    }

    /** The link ended. Without the profiles gone, it is kept to try again. */
    private async forget(link: Link): Promise<boolean> {
        const { store, browser } = this.options;
        const gone = await forgetAccount(store, link, browser);
        this.left = gone ? null : link;

        return gone;
    }

    private refusalText(refusal: NonNullable<Refusal>): string {
        return t(
            this.left === null ? `start.${refusal}` : 'start.unlinked_left',
        );
    }

    private state(): HostState {
        const { status } = this;

        if (this.link === null || this.refusal !== null || status?.outdated) {
            return 'attention';
        }

        if (status?.working) {
            return 'working';
        }

        if (this.paused) {
            return 'paused';
        }

        if (!status?.online) {
            return 'offline';
        }

        // An AI that rests after a limit comes back by itself.
        return Object.values(status.ai).some(
            (ai) => ai === 'ready' || ai === 'paused',
        )
            ? 'connected'
            : 'attention';
    }

    private text(state: HostState): string {
        switch (state) {
            case 'attention':
                return this.refusal !== null
                    ? this.refusalText(this.refusal)
                    : this.link === null
                      ? t('host.not_linked')
                      : this.status?.outdated
                        ? t('host.outdated')
                        : t('host.no_ai');
            case 'working':
                return t(this.paused ? 'host.pausing' : 'host.working');
            case 'offline':
                return t(
                    this.status?.online === false
                        ? 'host.offline'
                        : 'host.connecting',
                );
            default:
                return t(`host.${state}`);
        }
    }

    /** Only when something changed. */
    private tell(): void {
        const state = this.state();
        const { status } = this;
        const message: HostMessage = {
            type: 'status',
            state,
            text: this.text(state),
            linked: this.link !== null,
            server: this.link?.server ?? null,
            paused: this.paused,
            update: status?.latestVersion
                ? t('host.update', { version: status.latestVersion })
                : null,
            ais: Object.entries(status?.ai ?? {}).map(([name, ai]) => ({
                name: name as AiName,
                status: ai,
                text: t(`host.ai_${ai}`, aiPrograms[name as AiName]),
                install: aiPrograms[name as AiName].install,
            })),
        };
        const text = JSON.stringify(message);

        if (text !== this.lastSent) {
            this.lastSent = text;
            this.options.send(message);
        }
    }
}
