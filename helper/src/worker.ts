import { setTimeout as sleep } from 'node:timers/promises';
import { AiError } from './ai/provider.ts';
import type { AiAnswer, AiErrorCode, AiProvider } from './ai/provider.ts';
import {
    ForbiddenError,
    NotHeldError,
    UnlinkedError,
    UnreachableError,
} from './api.ts';
import type { HelperApi, StopState, Task } from './api.ts';
import { readTaskSchema } from './contracts.ts';
import { aiTasks, knownVersions } from './tasks.ts';
import { t } from './text.ts';

export type Timing = {
    pollMinMs: number;
    pollMaxMs: number;

    /** How long to leave the AI alone after each problem. */
    pauseMs: Record<AiErrorCode, number>;
};

export const defaultTiming: Timing = {
    pollMinMs: 2_000,
    pollMaxMs: 30_000,
    pauseMs: {
        // Otherwise one limit would use up every task in the queue.
        ai_limit: 5 * 60_000,
        ai_signed_out: 60_000,
        ai_missing: 60_000,
        ai_error: 30_000,
        ai_timeout: 0,
        invalid_result: 0,
    },
};

/** What becomes of the task. The person can repeat it in all cases but one. */
const stateAfter: Record<AiErrorCode, StopState> = {
    ai_limit: 'waiting_for_user',
    ai_signed_out: 'waiting_for_user',
    ai_missing: 'waiting_for_user',
    ai_timeout: 'failed',
    invalid_result: 'failed',
    ai_error: 'queued',
};

const STOP_TIMEOUT_MS = 5_000;

/**
 * Takes tasks one at a time and runs them, until the signal stops it. Rejects
 * with UnlinkedError or ForbiddenError when the web app no longer wants it.
 */
export class Worker {
    private readonly api: HelperApi;
    private readonly ai: AiProvider;
    private readonly signal: AbortSignal;
    private readonly log: (message: string) => void;
    private readonly timing: Timing;
    private pausedUntil = 0;
    private checkFirst = false;

    constructor(
        api: HelperApi,
        ai: AiProvider,
        signal: AbortSignal,
        log: (message: string) => void,
        timing = defaultTiming,
    ) {
        this.api = api;
        this.ai = ai;
        this.signal = signal;
        this.log = log;
        this.timing = timing;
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
        // Asks even with nothing to offer, so the web app sees it is alive.
        const capabilities = (await this.aiIsReady()) ? ['ai'] : [];

        // Not stopped by the signal: a task handed out meanwhile would be
        // held by nobody until its lease ends.
        const task = await this.api.next(capabilities, knownVersions());

        if (task !== null && this.signal.aborted) {
            await this.giveBack(task);

            return null;
        }

        return task;
    }

    private async aiIsReady(): Promise<boolean> {
        if (Date.now() < this.pausedUntil) {
            return false;
        }

        if (this.checkFirst) {
            const status = await this.ai.status();

            if (status !== 'ready') {
                this.pausedUntil =
                    Date.now() + this.timing.pauseMs.ai_signed_out;

                return false;
            }

            this.checkFirst = false;
        }

        return true;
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

    private async answer(task: Task, signal: AbortSignal): Promise<AiAnswer> {
        const prompt = aiTasks[task.type]?.[task.version];

        if (prompt === undefined) {
            throw new AiError('ai_error');
        }

        return this.ai.run(
            prompt(task.input),
            await readTaskSchema(task.type, task.version, 'result'),
            signal,
        );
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

        const code = error instanceof AiError ? error.code : 'ai_error';
        this.pausedUntil = Date.now() + this.timing.pauseMs[code];
        this.checkFirst = code === 'ai_signed_out' || code === 'ai_missing';
        this.log(this.stoppedText(task, code));
        await this.stop(task, stateAfter[code], code);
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
                seconds = await this.api.renew(task, done);
                end = asked + seconds * 1000;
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

    private stoppedText(
        task: Task,
        code: AiErrorCode | 'helper_stopped',
    ): string {
        return t('work.stopped', { id: task.id, reason: t(`error.${code}`) });
    }
}
