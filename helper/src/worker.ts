import { setTimeout as sleep } from 'node:timers/promises';
import { AiError, aiPrograms } from './ai/provider.ts';
import type {
    AiErrorCode,
    AiName,
    AiProvider,
    AiStatus,
} from './ai/provider.ts';
import {
    ForbiddenError,
    NotHeldError,
    UnlinkedError,
    UnreachableError,
} from './api.ts';
import type {
    AiReport,
    HelperApi,
    StopState,
    Task,
    TaskAnswer,
} from './api.ts';
import type { BrowserWindow } from './browser/browser.ts';
import { BrowserError } from './browser/errors.ts';
import type { BrowserErrorCode } from './browser/errors.ts';
import type { BrowserTask, BrowserTools } from './browser/tasks.ts';
import { readTaskSchema } from './contracts.ts';
import { LinkedInBlocked } from './linkedin/pages.ts';
import type { BlockingEvent } from './linkedin/pages.ts';
import type { LinkedInReports } from './linkedin/reports.ts';
import { aiTasks, knownVersions } from './tasks.ts';
import { t } from './text.ts';

export type Timing = {
    pollMinMs: number;
    pollMaxMs: number;

    /** How long to leave the AI alone after each problem. */
    pauseMs: Record<AiErrorCode, number>;

    /** How long an AI counts as ready before it is asked again. */
    recheckMs: number;

    /** How long to leave the browser alone, after a problem that may go away. */
    browserPauseMs: number;
};

type StopCode =
    | AiErrorCode
    | BrowserErrorCode
    | `linkedin_${BlockingEvent}`
    | 'helper_stopped';

export const defaultTiming: Timing = {
    pollMinMs: 2_000,
    pollMaxMs: 30_000,
    recheckMs: 10 * 60_000,
    pauseMs: {
        // Otherwise one limit would use up every task in the queue.
        ai_limit: 5 * 60_000,
        ai_signed_out: 60_000,
        ai_missing: 60_000,
        ai_error: 30_000,
        ai_timeout: 0,
        invalid_result: 0,
    },
    browserPauseMs: 30_000,
};

/** What becomes of the task. The person can repeat it in all cases but one. */
const stateAfter: Record<AiErrorCode | BrowserErrorCode, StopState> = {
    ai_limit: 'waiting_for_user',
    ai_signed_out: 'waiting_for_user',
    ai_missing: 'waiting_for_user',
    ai_timeout: 'failed',
    invalid_result: 'failed',
    ai_error: 'queued',
    browser_missing: 'waiting_for_user',
    browser_closed: 'waiting_for_user',
    browser_error: 'queued',
    address_not_allowed: 'failed',
    page_not_recognized: 'failed',
    not_allowed: 'failed',
};

const STOP_TIMEOUT_MS = 5_000;
const TIDY_EVERY_MS = 60 * 60_000;

type Reports = { reports: LinkedInReports };

/** An AI, with what is known about it. */
export type KnownAi = { provider: AiProvider; status: AiStatus };

/** A problem with one AI says nothing about the others. */
type WatchedAi = KnownAi & { pausedUntil: number; checkAt: number };

/**
 * Takes tasks one at a time and runs them, until the signal stops it. Rejects
 * with UnlinkedError or ForbiddenError when the web app no longer wants it.
 */
export class Worker {
    private readonly api: HelperApi;
    private readonly ais: WatchedAi[];
    private readonly signal: AbortSignal;
    private readonly log: (message: string) => void;
    private readonly timing: Timing;
    private readonly browser: (BrowserTools & Reports) | null;
    private browserPausedUntil = 0;
    private tidyAt = 0;

    constructor(
        api: HelperApi,
        ais: KnownAi[],
        signal: AbortSignal,
        log: (message: string) => void,
        timing = defaultTiming,
        browser: (BrowserTools & Reports) | null = null,
    ) {
        this.api = api;
        this.ais = ais.map((ai) => ({
            ...ai,
            pausedUntil: 0,
            checkAt:
                Date.now() +
                (ai.status === 'ready'
                    ? timing.recheckMs
                    : timing.pauseMs.ai_signed_out),
        }));
        this.signal = signal;
        this.log = log;
        this.timing = timing;
        this.browser = browser;
    }

    async run(): Promise<void> {
        const { pollMinMs, pollMaxMs } = this.timing;
        let delay = pollMinMs;
        let online = true;

        while (!this.signal.aborted) {
            let wait = 0;

            try {
                const task = await this.next();

                if (!online) {
                    online = true;
                    this.log(t('work.online'));
                }

                if (task !== null) {
                    delay = pollMinMs;
                    await this.work(task);

                    continue;
                }
            } catch (error) {
                if (this.signal.aborted) {
                    return;
                }

                if (!(error instanceof UnreachableError)) {
                    throw error;
                }

                if (online) {
                    online = false;
                    this.log(t('work.offline'));
                }

                wait = error.retryAfterMs;
            }

            await this.pause(Math.max(delay, wait), this.signal);
            delay = Math.min(delay * 1.5, pollMaxMs);
        }
    }

    private async next(): Promise<Task | null> {
        const ai = Object.fromEntries(
            await Promise.all(
                this.ais.map(async (item) => [
                    item.provider.name,
                    await this.report(item),
                ]),
            ),
        ) as AiReport;
        // Asks even with nothing to offer, so the web app sees it is alive.
        const capabilities = Object.values(ai).includes('ready') ? ['ai'] : [];
        const versions = knownVersions();

        if (this.browserIsReady()) {
            capabilities.push('browser');
            Object.assign(versions, await this.browserVersions());
        }

        // Not stopped by the signal: a task handed out meanwhile would be
        // held by nobody until its lease ends.
        const task = await this.api.next(capabilities, versions, ai);

        if (task !== null && this.signal.aborted) {
            await this.giveBack(task);

            return null;
        }

        return task;
    }

    private browserIsReady(): boolean {
        if (this.browser === null) {
            return false;
        }

        if (Date.now() >= this.tidyAt) {
            this.tidyAt = Date.now() + TIDY_EVERY_MS;
            void this.browser.screenshots.deleteOld();
        }

        return (
            Date.now() >= this.browserPausedUntil &&
            this.browser.browsers.isInstalled()
        );
    }

    /** Without LinkedIn while the web app does not know why it stopped. */
    private async browserVersions(): Promise<Record<string, number[]>> {
        const { tasks, reports } = this.browser!;
        const linkedIn = await reports.deliver(this.api);

        return knownVersions(
            Object.fromEntries(
                Object.entries(tasks).filter(
                    ([, versions]) =>
                        linkedIn ||
                        !Object.values(versions).some((task) => task.linkedIn),
                ),
            ),
        );
    }

    private async report(ai: WatchedAi): Promise<AiReport[AiName]> {
        if (ai.status === 'ready' && Date.now() < ai.pausedUntil) {
            return 'paused';
        }

        if (Date.now() >= ai.checkAt) {
            ai.status = await ai.provider.status();
            ai.checkAt =
                Date.now() +
                (ai.status === 'ready'
                    ? this.timing.recheckMs
                    : this.timing.pauseMs.ai_signed_out);
        }

        return ai.status;
    }

    private async work(task: Task): Promise<void> {
        const lost = new AbortController();
        const done = new AbortController();
        const renewing = this.keepLease(task, lost, done.signal);
        const signal = AbortSignal.any([this.signal, lost.signal]);
        this.log(t('work.started', { id: task.id }));

        try {
            const answer = await this.answer(task, signal);
            const accepted = await this.insist(
                () => this.api.complete(task, answer, signal),
                signal,
            );

            this.log(
                accepted
                    ? t('work.succeeded', { id: task.id })
                    : this.stoppedText(task, 'invalid_result'),
            );
        } catch (error) {
            await this.giveUp(task, lost.signal.reason ?? error);
        } finally {
            done.abort();
            await renewing;
        }
    }

    private async answer(task: Task, signal: AbortSignal): Promise<TaskAnswer> {
        const browserTask = this.browser?.tasks[task.type]?.[task.version];

        if (browserTask !== undefined) {
            return {
                result: await this.browse(task, browserTask, signal),
                provider: null,
                model: null,
            };
        }

        const prompt = aiTasks[task.type]?.[task.version];

        if (prompt === undefined) {
            throw new AiError('ai_error');
        }

        const ai = this.aiOf(task);

        // Never another one instead: the person chose this one.
        if (ai === undefined) {
            throw new AiError('ai_missing');
        }

        return ai.provider.run(
            prompt(task.input),
            await readTaskSchema(task.type, task.version, 'result'),
            signal,
        );
    }

    /** Run a browser task, and close its window whatever happens. */
    private async browse(
        task: Task,
        { hosts, profile, run, linkedIn, signIn }: BrowserTask,
        signal: AbortSignal,
    ): Promise<Record<string, unknown>> {
        const { browsers, screenshots } = this.browser!;
        let window: BrowserWindow | null = null;

        if (linkedIn && task.linkedin_enabled !== true) {
            throw new BrowserError('not_allowed');
        }

        try {
            return await run(task.input, {
                signal,
                open: async () =>
                    (window ??= await browsers.open(
                        profile,
                        hosts(task.input),
                        signal,
                    )),
                forget: () => browsers.forget(profile),
                keep: (part) =>
                    this.insist(
                        () => this.api.keepPart(task, part, signal),
                        signal,
                    ),
                beforeSubmitting: async () => {
                    const lease = await this.insist(
                        () => this.api.startSubmission(task, signal),
                        signal,
                    );

                    if (linkedIn && lease.linkedin_enabled !== true) {
                        throw new BrowserError('not_allowed');
                    }
                },
            });
        } catch (error) {
            signal.throwIfAborted();

            // TypeScript does not see that `open` sets it.
            const opened = window as BrowserWindow | null;
            const reason = explained(error, opened);
            const page = opened?.pages().at(-1);

            if (!signIn && page !== undefined) {
                await screenshots.take(page, codeOf(reason) ?? 'stopped');
            }

            throw reason;
        } finally {
            await (window as BrowserWindow | null)?.close();
        }
    }

    /** Never logs the error itself, which could quote the task. */
    private async giveUp(task: Task, error: unknown): Promise<void> {
        if (error instanceof UnlinkedError || error instanceof ForbiddenError) {
            throw error;
        }

        if (error instanceof NotHeldError) {
            this.log(t('work.dropped', { id: task.id }));

            return;
        }

        if (this.signal.aborted) {
            await this.giveBack(task);

            return;
        }

        if (error instanceof LinkedInBlocked) {
            await this.pauseLinkedIn(task, error);

            return;
        }

        if (error instanceof BrowserError) {
            if (error.code === 'browser_error') {
                this.browserPausedUntil =
                    Date.now() + this.timing.browserPauseMs;
            }

            this.log(this.stoppedText(task, error.code));
            await this.stop(task, stateAfter[error.code], error.code);

            return;
        }

        const code = error instanceof AiError ? error.code : 'ai_error';
        const ai = this.aiOf(task);

        if (ai !== undefined) {
            ai.pausedUntil = Date.now() + this.timing.pauseMs[code];

            if (code === 'ai_signed_out' || code === 'ai_missing') {
                ai.status = code === 'ai_missing' ? 'missing' : 'signed_out';
                ai.checkAt = ai.pausedUntil;
            }
        }

        this.log(this.stoppedText(task, code));
        await this.stop(task, stateAfter[code], code);
    }

    /**
     * Tell the web app first, so that nothing else starts on LinkedIn. If it
     * does not get through, the note stays and this helper offers no more
     * LinkedIn work until it does.
     */
    private async pauseLinkedIn(
        task: Task,
        error: LinkedInBlocked,
    ): Promise<void> {
        const reports = this.browser!.reports;
        await reports.add(error.event);
        this.log(this.stoppedText(task, codeOf(error)));
        await reports.deliver(this.api, AbortSignal.timeout(STOP_TIMEOUT_MS));
        await this.stop(task, 'waiting_for_user', codeOf(error));
    }

    /** An older web app names none, and only knew Claude. */
    private aiOf({ ai_provider: name }: Task): WatchedAi | undefined {
        return this.ais.find((ai) => ai.provider.name === (name ?? 'claude'));
    }

    /** The person stops the helper. */
    private async giveBack(task: Task): Promise<void> {
        this.log(this.stoppedText(task, 'helper_stopped'));
        await this.stop(task, 'queued', 'helper_stopped');
    }

    /** When this does not get through, the lease ends and frees the task. */
    private async stop(
        task: Task,
        state: StopState,
        code: string,
    ): Promise<void> {
        const signal = AbortSignal.timeout(STOP_TIMEOUT_MS);

        try {
            await this.insist(
                () => this.api.stop(task, state, code, signal),
                signal,
            );
        } catch (error) {
            if (
                error instanceof UnlinkedError ||
                error instanceof ForbiddenError
            ) {
                throw error;
            }
        }
    }

    /** Send again while there is no answer, until the signal stops it. */
    private async insist<T>(
        send: () => Promise<T>,
        signal: AbortSignal,
    ): Promise<T> {
        let delay = this.timing.pollMinMs / 2;

        for (;;) {
            try {
                return await send();
            } catch (error) {
                if (!(error instanceof UnreachableError)) {
                    throw error;
                }

                await this.pause(Math.max(delay, error.retryAfterMs), signal);
                signal.throwIfAborted();
                delay = Math.min(delay * 2, this.timing.pollMaxMs);
            }
        }
    }

    /**
     * Renew well before the lease ends. Counts with this computer's clock,
     * and aborts `lost` when the task is no longer ours.
     */
    private async keepLease(
        task: Task,
        lost: AbortController,
        done: AbortSignal,
    ): Promise<void> {
        let seconds = task.lease_seconds;
        let end = Date.now() + seconds * 1000;

        for (;;) {
            await this.pause((seconds * 1000) / 3, done);

            if (done.aborted) {
                return;
            }

            const asked = Date.now();

            try {
                const lease = await this.api.renew(task, done);
                seconds = lease.lease_seconds;
                end = asked + seconds * 1000;

                if (
                    lease.linkedin_enabled !== true &&
                    this.browser?.tasks[task.type]?.[task.version]?.linkedIn
                ) {
                    lost.abort(new BrowserError('not_allowed'));

                    return;
                }
            } catch (error) {
                if (done.aborted) {
                    return;
                }

                if (!(error instanceof UnreachableError)) {
                    lost.abort(error);

                    return;
                }

                if (Date.now() >= end) {
                    lost.abort(new NotHeldError());

                    return;
                }
            }
        }
    }

    private async pause(ms: number, signal: AbortSignal): Promise<void> {
        await sleep(ms, undefined, { signal }).catch(() => undefined);
    }

    private stoppedText(task: Task, code: StopCode): string {
        const program = aiPrograms[task.ai_provider ?? 'claude'];

        return t('work.stopped', {
            id: task.id,
            reason: t(`error.${code}`, program),
        });
    }
}

/** An error that says what to do with the task, and quotes nothing. */
function explained(error: unknown, window: BrowserWindow | null): Error {
    if (
        error instanceof BrowserError ||
        error instanceof LinkedInBlocked ||
        error instanceof NotHeldError ||
        error instanceof UnlinkedError ||
        error instanceof ForbiddenError
    ) {
        return error;
    }

    return new BrowserError(
        window?.isClosed ? 'browser_closed' : 'browser_error',
    );
}

function codeOf(error: LinkedInBlocked): `linkedin_${BlockingEvent}`;
function codeOf(error: Error): StopCode | null;
function codeOf(error: Error): StopCode | null {
    return error instanceof LinkedInBlocked
        ? `linkedin_${error.event}`
        : error instanceof BrowserError
          ? error.code
          : null;
}
