import { existsSync, mkdtempSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';
import { HelperApi } from '../../src/api.ts';
import type { Task } from '../../src/api.ts';
import { Browsers } from '../../src/browser/browser.ts';
import { Screenshots } from '../../src/browser/screenshots.ts';
import type { BrowserTask, BrowserWork } from '../../src/browser/tasks.ts';
import { openLinkedIn } from '../../src/linkedin/pages.ts';
import { LinkedInReports } from '../../src/linkedin/reports.ts';
import { linkedInTasks } from '../../src/linkedin/tasks.ts';
import type { LinkedInSite } from '../../src/linkedin/tasks.ts';
import { Worker } from '../../src/worker.ts';
import type { KnownAi } from '../../src/worker.ts';
import { PASSWORD, startFakeLinkedIn, testBrowser } from './fake-linkedin.ts';
import { fakeWebApp, timing, TOKEN } from './web-app.ts';

const noAi: KnownAi = {
    status: 'ready',
    provider: {
        name: 'claude',
        status: () => Promise.resolve('ready'),
        signIn: () => Promise.resolve(),
        run: () => Promise.reject(new Error('unused')),
    },
};

export function task(type: string, more: Partial<Task> = {}): Task {
    return {
        id: type,
        type,
        version: 1,
        attempt: 1,
        input: {},
        lease_seconds: 60,
        linkedin_enabled: true,
        ...more,
    };
}

/** Tasks for what later ones do: work on a page without the person. */
export function visiting(
    url: string,
    more: Partial<BrowserTask> = {},
    then: (work: BrowserWork) => Promise<void> = () => Promise.resolve(),
): Record<number, BrowserTask> {
    return {
        1: {
            profile: 'linkedin',
            hosts: () => ['127.0.0.1'],
            linkedIn: true,
            run: async (_, work) => {
                const window = await work.open();
                await openLinkedIn(
                    window,
                    await window.page(),
                    url,
                    more.profile === 'general'
                        ? 'without_session'
                        : 'with_session',
                );
                await then(work);

                return { text: 'x' };
            },
            ...more,
        },
    };
}

export async function setUpBrowser(context: TestContext) {
    const folder = mkdtempSync(join(tmpdir(), 'helper-browser-'));
    const linkedIn = await startFakeLinkedIn();
    const app = await fakeWebApp(context);
    app.answers['renew'] = () => ({
        status: 200,
        body: { lease_seconds: 60, linkedin_enabled: true },
    });
    const browsers = new Browsers(folder, {
        findProgram: testBrowser,
        headless: true,
    });
    const reports = new LinkedInReports(folder);
    const log: string[] = [];
    const stops: (() => Promise<void>)[] = [];

    // Nothing that may have been submitted goes back.
    const isBackInQueue = ({ body }: { body: Record<string, unknown> }) =>
        body['state'] === 'queued' && app.of('submission').length === 0;

    const start = (
        queued: Task[],
        extra: Record<string, Record<number, BrowserTask>> = {},
        site: Partial<LinkedInSite> = {},
    ) => {
        // Like the web app, it hands out again what went back to the queue,
        // such as when the browser did not open in time.
        let given: Task | null = null;
        let seen = app.of('stop').length;
        app.answers['next'] = () => {
            const back = app.of('stop').slice(seen).some(isBackInQueue);
            seen = app.of('stop').length;
            given = back ? given : (queued.shift() ?? null);

            return { status: 200, body: { task: given } };
        };
        const stop = new AbortController();
        const running = new Worker(
            new HelperApi({ server: app.address, token: TOKEN }, '0.1.0'),
            [noAi],
            stop.signal,
            (message) => log.push(message),
            timing,
            {
                browsers,
                reports,
                screenshots: new Screenshots(folder),
                tasks: {
                    ...linkedInTasks({ ...linkedIn.site, ...site }),
                    ...extra,
                },
            },
        ).run();
        const end = async () => {
            stop.abort();
            await running;
        };
        stops.push(end);

        return end;
    };

    context.after(async () => {
        // Why it failed is often only here: tasks that stopped, and the code.
        if ('passed' in context && !context.passed) {
            context.diagnostic(
                JSON.stringify(app.of('stop').map(({ body }) => body)),
            );
        }

        for (const stop of stops) {
            await stop();
        }

        linkedIn.close();
        rmSync(folder, { recursive: true, force: true, maxRetries: 10 });
    });

    return {
        app,
        browsers,
        folder,
        linkedIn,
        log,
        reports,
        start,
        /** The stops that ended a task. */
        ends: () => app.of('stop').filter((stop) => !isBackInQueue(stop)),
        pictures: () => {
            const pictures = join(folder, 'screenshots');

            return existsSync(pictures) ? readdirSync(pictures) : [];
        },
    };
}

/** Sign in the way the person does, in the window the helper opened. */
export function signingIn(browsers: Browsers, submit = true): Promise<void> {
    const open = browsers.open.bind(browsers);

    return new Promise((resolve, reject) => {
        browsers.open = async (...args) => {
            const window = await open(...args);
            browsers.open = open;
            void (async () => {
                const page = await window.page();
                const field = page.locator('[name=session_password]');
                await field.fill(PASSWORD);

                if (submit) {
                    await page.locator('button').click();
                }
            })().then(resolve, reject);

            return window;
        };
    });
}
