import type { AiName, AiStatus } from './ai/provider.ts';
import type { Link } from './link.ts';
import type { LinkedInEvent } from './linkedin/pages.ts';

/** `contracts/README.md` describes the API. */
export type Task = {
    id: string;
    type: string;
    version: number;
    attempt: number;
    input: Record<string, unknown>;
    lease_seconds: number;

    /** Missing counts as off. */
    linkedin_enabled?: boolean;

    /** The AI the person chose. An older web app does not say. */
    ai_provider?: AiName | null;
};

/** For how long the task is held from now on, and what may be done with it. */
export type Lease = { lease_seconds: number; linkedin_enabled?: boolean };

/** What a task produced. Only an AI task says which AI answered. */
export type TaskAnswer = {
    result: unknown;
    provider: string | null;
    model: string | null;
};

/** How each AI is right now. `paused` is ready, but not used for a while. */
export type AiReport = Record<AiName, AiStatus | 'paused'>;

export type NextAnswer = {
    task: Task | null;

    /** Only when it is newer than this helper. */
    latestVersion: string | null;
};

export type StopState = 'queued' | 'failed' | 'waiting_for_user';

/** 401: the person removed this helper. */
export class UnlinkedError extends Error {}

/** 403: the person may no longer use the app. */
export class ForbiddenError extends Error {}

/** 426: this version is too old for the web app, which gives it no tasks. */
export class OutdatedError extends Error {
    readonly latestVersion: string | null;

    constructor(latestVersion: string | null) {
        super('This version of the helper is too old.');
        this.latestVersion = latestVersion;
    }
}

/** 409 or 404: this helper does not hold the task. Stop working on it. */
export class NotHeldError extends Error {}

/** The code to link is unknown, used or too old. */
export class InvalidCodeError extends Error {}

/** No usable answer. Nothing changed, so the same request can go again. */
export class UnreachableError extends Error {
    readonly retryAfterMs: number;

    constructor(retryAfterMs = 0) {
        super('The web app did not answer as expected.');
        this.retryAfterMs = retryAfterMs;
    }
}

const TIMEOUT_MS = 15_000;

/** Swap a code for the token of a new helper. */
export async function linkComputer(
    server: string,
    body: { code: string; name: string; version: string },
): Promise<Link> {
    const response = await post(server, 'link', body);

    if (response.status === 422) {
        throw new InvalidCodeError();
    }

    const { token } = (await readAnswer(response)) as { token?: unknown };

    if (typeof token !== 'string' || token === '') {
        throw new UnreachableError();
    }

    return { server, token };
}

export class HelperApi {
    private readonly link: Link;
    private readonly version: string;

    constructor(link: Link, version: string) {
        this.link = link;
        this.version = version;
    }

    async next(
        capabilities: string[],
        versions: Record<string, number[]>,
        ai: Partial<AiReport>,
        paused = false,
        signal?: AbortSignal,
    ): Promise<NextAnswer> {
        const response = await this.request(
            'tasks/next',
            { capabilities, versions, ai, ...(paused ? { paused } : {}) },
            signal,
        );

        if (response.status === 426) {
            throw new OutdatedError(
                latestVersion(await response.json().catch(() => null)),
            );
        }

        const answer = await readAnswer(response);

        return {
            task: (answer as { task: Task | null }).task,
            latestVersion: latestVersion(answer),
        };
    }

    async renew(task: Task, signal?: AbortSignal): Promise<Lease> {
        return (await this.send(
            `tasks/${task.id}/renew`,
            { attempt: task.attempt },
            signal,
        )) as Lease;
    }

    /** Ask right before submitting anything, and submit only if it resolves. */
    async startSubmission(task: Task, signal?: AbortSignal): Promise<Lease> {
        return (await this.send(
            `tasks/${task.id}/submission`,
            { attempt: task.attempt },
            signal,
        )) as Lease;
    }

    /** The web app keeps it even if the task never finishes. */
    async keepPart(
        task: Task,
        part: object,
        signal?: AbortSignal,
    ): Promise<void> {
        const response = await this.request(
            `tasks/${task.id}/part`,
            { attempt: task.attempt, part },
            signal,
        );

        // It was refused, which also ended the task.
        if (response.status === 422) {
            throw new NotHeldError();
        }

        await readAnswer(response);
    }

    async reportLinkedIn(
        event: LinkedInEvent,
        signal?: AbortSignal,
    ): Promise<void> {
        await this.send('linkedin/report', { event }, signal);
    }

    /** False when the web app refused the result, which fails the task. */
    async complete(
        task: Task,
        { result, provider, model }: TaskAnswer,
        signal?: AbortSignal,
    ): Promise<boolean> {
        const response = await this.request(
            `tasks/${task.id}/result`,
            { attempt: task.attempt, result, provider, model },
            signal,
        );

        if (response.status === 422) {
            return false;
        }

        await readAnswer(response);

        return true;
    }

    async stop(
        task: Task,
        state: StopState,
        errorCode: string,
        signal?: AbortSignal,
        resumesInMs: number | null = null,
    ): Promise<void> {
        await this.send(
            `tasks/${task.id}/stop`,
            {
                attempt: task.attempt,
                state,
                error_code: errorCode,
                ...(resumesInMs === null
                    ? {}
                    : { resumes_in: Math.ceil(resumesInMs / 1000) }),
            },
            signal,
        );
    }

    private async send(
        path: string,
        body: object,
        signal?: AbortSignal,
    ): Promise<object> {
        return readAnswer(await this.request(path, body, signal));
    }

    private request(
        path: string,
        body: object,
        signal?: AbortSignal,
    ): Promise<Response> {
        return post(
            this.link.server,
            path,
            body,
            {
                Authorization: `Bearer ${this.link.token}`,
                'X-Helper-Version': this.version,
            },
            signal,
        );
    }
}

/** It is shown to the person, so nothing but a version gets through. */
function latestVersion(answer: unknown): string | null {
    const version = (answer as { latest_version?: unknown } | null)
        ?.latest_version;

    return typeof version === 'string' && /^\d+\.\d+\.\d+$/.test(version)
        ? version
        : null;
}

async function post(
    server: string,
    path: string,
    body: object,
    headers: Record<string, string> = {},
    signal?: AbortSignal,
): Promise<Response> {
    const timeout = AbortSignal.timeout(TIMEOUT_MS);

    try {
        return await fetch(`${server}/api/helper/v1/${path}`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...headers,
            },
            body: JSON.stringify(body),
            // The token and the results only go to the address that was linked.
            redirect: 'error',
            signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
        });
    } catch {
        signal?.throwIfAborted();

        throw new UnreachableError();
    }
}

async function readAnswer(response: Response): Promise<object> {
    if (response.ok) {
        const answer: unknown = await response.json().catch(() => null);

        if (typeof answer === 'object' && answer !== null) {
            return answer;
        }

        throw new UnreachableError();
    }

    await response.body?.cancel();

    switch (response.status) {
        case 401:
            throw new UnlinkedError();
        case 403:
            throw new ForbiddenError();
        case 404:
        case 409:
            throw new NotHeldError();
        default: {
            const seconds = Number(response.headers.get('Retry-After'));

            throw new UnreachableError(seconds > 0 ? seconds * 1000 : 0);
        }
    }
}
