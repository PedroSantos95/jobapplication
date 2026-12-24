/// <reference lib="dom" />
import { setTimeout as sleep } from 'node:timers/promises';
import type { Page } from 'playwright-core';
import { ForbiddenError, NotHeldError, UnlinkedError } from '../api.ts';
import type { BrowserWindow } from '../browser/browser.ts';
import { BrowserError } from '../browser/errors.ts';
import type { LinkedInSite } from './tasks.ts';

/** What stops all the work on LinkedIn. */
export type BlockingEvent =
    | 'captcha'
    | 'security_check'
    | 'warning'
    | 'signed_out'
    | 'sign_in_page'

    /** It did not say whether an application was sent, for whatever reason. */
    | 'unconfirmed';

/** Also the events of `linkedin/report` in the contract. */
export type LinkedInEvent = BlockingEvent | 'session_removed';

/**
 * LinkedIn objects to something. The work stops and waits for the person: the
 * helper never answers a check or tries another way.
 */
export class LinkedInBlocked extends Error {
    readonly event: BlockingEvent;

    constructor(event: BlockingEvent) {
        super(`LinkedIn stopped the work with ${event}.`);
        this.event = event;
    }
}

export type PageState =
    | 'signed_in'
    | 'sign_in'
    | 'captcha'
    | 'security_check'
    | 'warning'
    | 'other';

const SIGN_IN = /^\/(login|uas|signup|authwall|checkpoint\/(lg|rm|rp))(\/|$)/i;

/** The invisible kind is on ordinary pages and asks nothing of anyone. */
const CAPTCHA = [
    'iframe[src*="captcha" i]:not([src*="size=invisible" i])',
    'iframe[src*="arkoselabs" i]',
    'iframe[title*="captcha" i]:not([src*="size=invisible" i])',
    '#captcha-internal',
].join(', ');

const WARNING = [
    /account (has been |is |was )?(temporarily |permanently )?(restricted|suspended|limited)/i,
    /(unusual|suspicious|automated) activity/i,
    /automat(ed|ion) tools?/i,
    /too many requests/i,
    /conta (foi |está |temporariamente )*(restringida|restrita|suspensa|limitada)/i,
    /(atividade|actividade) (invulgar|suspeita|automatizada|incomum)/i,
    /ferramentas? (automatizadas?|de automatização)/i,
];

/** LinkedIn answers with these when it refuses a visitor. */
const REFUSED = new Set([403, 429, 999]);

/**
 * What kind of page this is. It looks at the address, at headings and at
 * which elements are there, never at what is in a field or at cookies.
 * `headings` is empty when those are not from LinkedIn.
 */
export async function readPage(
    page: Page,
    headings = 'h1, h2, ',
): Promise<PageState> {
    const path = URL.canParse(page.url()) ? new URL(page.url()).pathname : '';

    if (await isVisible(page, CAPTCHA)) {
        return 'captcha';
    }

    const notices = await page
        .locator(`${headings}[role=alert], [role=alertdialog]`)
        .allInnerTexts();

    if (notices.some((text) => WARNING.some((sign) => sign.test(text)))) {
        return 'warning';
    }

    if (SIGN_IN.test(path)) {
        return 'sign_in';
    }

    if (/^\/checkpoint(\/|$)/i.test(path)) {
        return 'security_check';
    }

    // Without a session LinkedIn sends this address to the sign-in page.
    return /^\/feed(\/|$)/i.test(path) &&
        !(await isVisible(page, 'input[type=password]'))
        ? 'signed_in'
        : 'other';
}

/**
 * Open a LinkedIn page for a task that works by itself. Rejects with
 * LinkedInBlocked when LinkedIn does not want it. `isExpected` says that the
 * headings are the content the task came for, such as the title of a job, and
 * not a warning.
 */
export async function openLinkedIn(
    window: BrowserWindow,
    page: Page,
    url: string,
    session: 'with_session' | 'without_session',
    isExpected?: (page: Page) => Promise<boolean>,
): Promise<number | null> {
    const status = await window.visit(page, url);

    await checkLinkedIn(page, session, isExpected);
    ensureNotRefused(status);

    return status;
}

/** Call it again after each step, because a check can appear at any time. */
export async function checkLinkedIn(
    page: Page,
    session: 'with_session' | 'without_session',
    isExpected?: (page: Page) => Promise<boolean>,
): Promise<void> {
    const state = await readPage(
        page,
        (await isExpected?.(page)) ? '' : undefined,
    );

    if (state === 'sign_in') {
        throw new LinkedInBlocked(
            session === 'with_session' ? 'signed_out' : 'sign_in_page',
        );
    }

    if (state !== 'signed_in' && state !== 'other') {
        throw new LinkedInBlocked(state);
    }
}

/** What a task needs to keep an eye on its page. */
export type View = {
    page: Page;
    session: 'with_session' | 'without_session';
    isExpected: (page: Page) => Promise<boolean>;
    site: Pick<LinkedInSite, 'lookEveryMs' | 'settleMs' | 'settleMaxMs'>;
    signal: AbortSignal;
};

/**
 * Look at the page until `seen` finds what it wants, for at least `atLeastMs`.
 * False when it did not come and the page stopped changing. A page that is
 * still loading or drawing gets up to `settleMaxMs` more, because a challenge
 * may be on its way. That rejects with LinkedInBlocked as soon as it is there.
 */
export async function watch(
    view: View,
    seen: () => Promise<boolean> = () => Promise.resolve(false),
    atLeastMs = 0,
): Promise<boolean> {
    const { page, session, isExpected, site, signal } = view;
    const start = Date.now();
    const end = start + atLeastMs + site.settleMaxMs;
    let last: string | null = null;
    let since = start;

    /** What the page is like now, null while it cannot be told. */
    const look = async (): Promise<string | true | null> => {
        try {
            if (await seen()) {
                return true;
            }

            await checkLinkedIn(page, session, isExpected);

            return await page.evaluate(() =>
                document.readyState === 'complete'
                    ? `${location.href} ${document.querySelectorAll('*').length}`
                    : null,
            );
        } catch (error) {
            if (error instanceof LinkedInBlocked || page.isClosed()) {
                throw error;
            }

            // Another page is taking its place.
            return null;
        }
    };

    while (Date.now() < end) {
        // A page that does not answer must not hold the task.
        const now = await Promise.race([
            look(),
            sleep(end - Date.now(), null, { signal, ref: false }),
        ]);

        if (now === true) {
            return true;
        }

        if (now === null || now !== last) {
            last = now;
            since = Date.now();
        } else if (
            Date.now() - since >= site.settleMs &&
            Date.now() - start >= atLeastMs
        ) {
            return false;
        }

        await sleep(site.lookEveryMs, undefined, { signal });
    }

    return false;
}

/**
 * Run a part of a task on the page. When it fails because the page is not as
 * expected, a challenge that is still appearing is the reason that counts.
 */
export async function unlessBlocked<T>(
    view: View,
    run: () => Promise<T>,
): Promise<T> {
    try {
        return await run();
    } catch (error) {
        if (
            !view.signal.aborted &&
            !view.page.isClosed() &&
            !isDecided(error)
        ) {
            await watch(view);
        }

        throw error;
    }
}

/** Whatever the page shows, the work is over. */
function isDecided(error: unknown): boolean {
    return (
        error instanceof LinkedInBlocked ||
        error instanceof NotHeldError ||
        error instanceof UnlinkedError ||
        error instanceof ForbiddenError ||
        (error instanceof BrowserError && error.code === 'not_allowed')
    );
}

export function ensureNotRefused(status: number | null): void {
    if (status !== null && REFUSED.has(status)) {
        throw new LinkedInBlocked('warning');
    }
}

async function isVisible(page: Page, selector: string): Promise<boolean> {
    return (await page.locator(selector).filter({ visible: true }).count()) > 0;
}
