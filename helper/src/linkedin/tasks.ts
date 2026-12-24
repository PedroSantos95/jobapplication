import { setTimeout as sleep } from 'node:timers/promises';
import type { BrowserWindow } from '../browser/browser.ts';
import type { BrowserTasks } from '../browser/tasks.ts';
import { applyToJob } from './apply.ts';
import { ensureNotRefused, LinkedInBlocked, readPage } from './pages.ts';
import type { PageState } from './pages.ts';
import { searchJobs } from './search.ts';

export type LinkedInSite = {
    origin: string;
    home: string;
    hosts: string[];

    /** How long the person has to sign in. */
    signInMs: number;
    lookEveryMs: number;

    /** How long to wait before each page of a search. */
    betweenPagesMs: number;

    /** How long a step of an application form may take to appear. */
    pageMs: number;

    /** How long to wait for LinkedIn to say that an application was sent. */
    confirmMs: number;

    /** How long a page stays the same before it counts as settled. */
    settleMs: number;

    /** How much longer a page that keeps changing is looked at. */
    settleMaxMs: number;
};

export const linkedInSite: LinkedInSite = {
    origin: 'https://www.linkedin.com',
    home: 'https://www.linkedin.com/feed/',
    hosts: ['linkedin.com'],
    signInMs: 10 * 60_000,
    lookEveryMs: 1_000,
    betweenPagesMs: 3_000,
    pageMs: 15_000,
    confirmMs: 30_000,
    settleMs: 5_000,
    settleMaxMs: 15_000,
};

/** Tests give it a local site that imitates LinkedIn. */
export function linkedInTasks(site = linkedInSite): BrowserTasks {
    const shared = {
        profile: 'linkedin',
        hosts: () => site.hosts,
        linkedIn: true,
    } as const;

    return {
        linkedin_connect: {
            1: {
                ...shared,
                signIn: true,
                run: async (_, { open, signal }) => ({
                    connected: await waitForSession(await open(), site, signal),
                }),
            },
        },
        linkedin_disconnect: {
            1: {
                ...shared,
                run: async (_, { forget }) => {
                    await forget();

                    return { removed: true };
                },
            },
        },
        linkedin_search: {
            1: {
                ...shared,
                profile: 'visitor',
                run: (input, work) => searchJobs(input, work, site),
            },
        },
        linkedin_apply: {
            1: {
                ...shared,
                run: (input, work) => applyToJob(input, work, site),
            },
        },
    };
}

/**
 * Wait until the person is signed in. They do everything in the window
 * themselves, including any check. False when they close it or take too long.
 */
async function waitForSession(
    window: BrowserWindow,
    site: LinkedInSite,
    signal: AbortSignal,
): Promise<boolean> {
    ensureNotRefused(await window.visit(await window.page(), site.home));

    const end = Date.now() + site.signInMs;
    let last: PageState = 'other';

    while (!window.isClosed && Date.now() < end) {
        last = (await readWindow(window)) ?? last;

        if (last === 'signed_in') {
            return true;
        }

        await sleep(site.lookEveryMs, undefined, { signal });
    }

    // The person left a check or a warning unanswered.
    if (last === 'captcha' || last === 'security_check' || last === 'warning') {
        throw new LinkedInBlocked(last);
    }

    return false;
}

/** Null when no page could be read, for example while one loads. */
async function readWindow(window: BrowserWindow): Promise<PageState | null> {
    let state: PageState | null = null;

    for (const page of window.pages()) {
        state = await readPage(page).catch(() => state);

        if (state === 'signed_in') {
            return state;
        }
    }

    return state;
}
