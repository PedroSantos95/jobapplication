import { setTimeout as sleep } from 'node:timers/promises';
import { BrowserError } from '../browser/errors.ts';
import type { BrowserWork } from '../browser/tasks.ts';
import {
    isPageOf,
    readEasyApply,
    readJob,
    readResults,
    showsJobs,
} from './jobs.ts';
import type { Listed } from './jobs.ts';
import { openLinkedIn, unlessBlocked, watch } from './pages.ts';
import type { View } from './pages.ts';
import type { LinkedInSite } from './tasks.ts';

/** `linkedin_search/v1/input.json` */
type Search = {
    keywords: string;
    location: string | null;
    remote: boolean;
    posted_within: 'day' | 'week' | 'month' | null;
    max_pages: number;
    max_jobs: number;
};

const SECONDS = { day: 86_400, week: 604_800, month: 2_592_000 };

/** This many unreadable jobs, and none readable, is a new layout. */
const UNREADABLE = 3;

/**
 * Read the public pages of a search, one page at a time. Each job is sent as
 * soon as it is read, so nothing found is lost when the run stops.
 */
export async function searchJobs(
    input: Record<string, unknown>,
    work: BrowserWork,
    site: LinkedInSite,
): Promise<{ more: boolean }> {
    const search = input as Search;

    // Nobody ever has a session in this window, not even by accident.
    await work.forget();
    const window = await work.open();
    const page = await window.page();
    const view: View = {
        page,
        session: 'without_session',
        isExpected: showsJobs,
        site,
        signal: work.signal,
    };
    const seen = new Set<string>();
    let listed = 0;
    let read = 0;
    let unreadable = 0;
    let opened = false;

    const visit = async (url: string): Promise<number | null> => {
        if (opened) {
            await sleep(site.betweenPagesMs, undefined, {
                signal: work.signal,
            });
        }

        opened = true;
        const status = await openLinkedIn(
            window,
            page,
            url,
            'without_session',
            showsJobs,
        );

        if (status !== null && status >= 500) {
            throw new BrowserError('browser_error');
        }

        return status;
    };

    return unlessBlocked(view, readPages);

    async function readPages(): Promise<{ more: boolean }> {
        for (let number = 1; number <= search.max_pages; number++) {
            await visit(resultsAddress(site.origin, search, listed));
            const results = await readResults(page);

            if (results === null) {
                if (number === 1) {
                    throw new BrowserError('page_not_recognized');
                }

                // The end of the list, unless something else is on its way.
                await watch(view);
            }

            const jobs = (results ?? []).filter(({ id }) => !seen.has(id));

            if (jobs.length === 0) {
                return ended(false);
            }

            listed += results!.length;

            for (const job of jobs) {
                if (seen.size === search.max_jobs) {
                    return ended(true);
                }

                seen.add(job.id);
                const status = await visit(
                    `${site.origin}/jobs/view/${job.id}`,
                );
                await keepJob(job, status !== 404 && status !== 410);
            }
        }

        return ended(true);
    }

    async function keepJob(job: Listed, exists: boolean): Promise<void> {
        // LinkedIn may lead to other jobs when this one is gone.
        const found = exists && isPageOf(job.id, page);
        const data = found ? await readJob(page, job) : null;

        if (exists && data === null) {
            await watch(view);
        }

        if (data !== null) {
            read++;
        } else if (found) {
            unreadable++;
            ensureRecognized(UNREADABLE);
        }

        await work.keep({
            id: job.id,
            easy_apply: data === null ? null : await readEasyApply(page),
            job: data,
        });
    }

    function ensureRecognized(limit: number): void {
        if (read === 0 && unreadable >= limit) {
            throw new BrowserError('page_not_recognized');
        }
    }

    function ended(more: boolean): { more: boolean } {
        ensureRecognized(1);

        return { more };
    }
}

function resultsAddress(origin: string, search: Search, start: number): string {
    const url = new URL('/jobs/search', origin);
    url.searchParams.set('keywords', search.keywords);

    if (search.location !== null) {
        url.searchParams.set('location', search.location);
    }

    if (search.remote) {
        url.searchParams.set('f_WT', '2');
    }

    if (search.posted_within !== null) {
        url.searchParams.set('f_TPR', `r${SECONDS[search.posted_within]}`);
    }

    if (start > 0) {
        url.searchParams.set('start', String(start));
    }

    return url.href;
}
