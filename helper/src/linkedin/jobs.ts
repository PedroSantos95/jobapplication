import type { Page } from 'playwright-core';

/**
 * How the public job pages of LinkedIn are read. Everything that depends on
 * their layout is here, and only what describes a job is read: never the
 * people a page also shows, such as who published it.
 */

/** A job in a list of results. */
export type Listed = { id: string; date: string | null };

/** The `job` of `linkedin_search/v1/part.json`. */
export type FoundJob = {
    title: string;
    hiringOrganization: string;
    jobLocation: (string | { address: Record<string, string | null> })[];
    jobLocationType: string | null;
    employmentType: string[];
    description: string;
    datePosted: string | null;
    validThrough: string | null;
};

const MAX_TEXT = 1_000;
const MAX_DESCRIPTION = 200_000;

const CARDS = '[data-entity-urn*="jobPosting:"]';
const LINKS = 'main a[href*="/jobs/view/"]';
const COUNT = '.results-context-header__job-count';
const NOTHING_FOUND =
    /^((we )?couldn.t find|no (matching )?(jobs|results)|não (foi possível encontrar|encontrámos|há (ofertas|resultados|vagas)))/i;

const TITLE = '.top-card-layout__title, .topcard__title';
const COMPANY = '.topcard__org-name-link, .topcard__flavor:not([class*="--"])';
const PLACE = '.topcard__flavor--bullet';
const DESCRIPTION = '.show-more-less-html__markup';
const APPLY_HERE = '[data-tracking-control-name*="apply-link-onsite"]';
const APPLY_ELSEWHERE =
    '[data-tracking-control-name*="apply-link-offsite"], code#applyUrl';

/** The jobs of a page of results, or null when it does not look like one. */
export async function readResults(page: Page): Promise<Listed[] | null> {
    // First, because an empty page may suggest jobs nobody searched for.
    if (await foundNothing(page)) {
        return [];
    }

    const read = (selector: string, attribute: string, container: string) =>
        page.locator(selector).evaluateAll(
            (elements, names) =>
                elements.map((element) => ({
                    value: String(element.getAttribute(names.attribute)),
                    date:
                        element
                            .closest(names.container)
                            ?.querySelector('time[datetime]')
                            ?.getAttribute('datetime') ?? null,
                })),
            { attribute, container },
        ) as Promise<{ value: string; date: string | null }[]>;
    let found = await read(CARDS, 'data-entity-urn', CARDS);

    if (found.length === 0) {
        found = await read(LINKS, 'href', 'li');
    }

    const jobs = new Map<string, Listed>();

    for (const { value, date } of found) {
        const id =
            /jobPosting:(\d+)/.exec(value)?.[1] ?? jobIdOf(value, page.url());

        if (id !== null && !jobs.has(id)) {
            jobs.set(id, { id, date: text(date) });
        }
    }

    return jobs.size > 0 ? [...jobs.values()] : null;
}

/** Whether the page is still the one of this job, and not where it led to. */
export function isPageOf(id: string, page: Page): boolean {
    return jobIdOf(page.url()) === id;
}

/** The page of a job as people without a session see it. */
export async function isPublicJobPage(page: Page): Promise<boolean> {
    return (await page.locator(TITLE).count()) > 0;
}

/** The job of a page, or null when it does not have what a job needs. */
export async function readJob(
    page: Page,
    { date }: Listed,
): Promise<FoundJob | null> {
    const posting = (await structuredData(page)) ?? {};
    const title = text(posting['title']) ?? (await textOf(page, TITLE));
    const company =
        text(nameOf(posting['hiringOrganization'])) ??
        (await textOf(page, COMPANY));
    const description =
        text(posting['description'], MAX_DESCRIPTION) ??
        text(await htmlOf(page, DESCRIPTION), MAX_DESCRIPTION);

    if (title === null || company === null || description === null) {
        return null;
    }

    const places = list(posting['jobLocation'])
        .map(placeOf)
        .filter((place) => place !== null)
        .slice(0, 20);
    const shown = places.length > 0 ? null : await textOf(page, PLACE);

    return {
        title,
        hiringOrganization: company,
        jobLocation: shown === null ? places : [shown],
        jobLocationType: text(list(posting['jobLocationType'])[0]),
        employmentType: list(posting['employmentType'])
            .map((type) => text(type))
            .filter((type) => type !== null)
            .slice(0, 10),
        description,
        datePosted: text(posting['datePosted']) ?? date,
        validThrough: text(posting['validThrough']),
    };
}

/** Whether one applies on LinkedIn itself. Null when the page does not say. */
export async function readEasyApply(page: Page): Promise<boolean | null> {
    if ((await page.locator(APPLY_ELSEWHERE).count()) > 0) {
        return false;
    }

    return (await page.locator(APPLY_HERE).count()) > 0 ? true : null;
}

/**
 * Whether the headings of a page are the titles and searches of other people,
 * which may contain any word.
 */
export async function showsJobs(page: Page): Promise<boolean> {
    return (
        (await page.locator(`${CARDS}, ${LINKS}, ${TITLE}, ${COUNT}`).count()) >
            0 ||
        (await foundNothing(page)) ||
        (await structuredData(page)) !== null
    );
}

async function foundNothing(page: Page): Promise<boolean> {
    const headings = await page.locator('h1, h2').allInnerTexts();
    const counts = await page.locator(COUNT).allInnerTexts();

    return (
        headings.some((heading) => NOTHING_FOUND.test(heading.trim())) ||
        counts.some((count) => /^\s*0(\s|$)/.test(count))
    );
}

/** The `JobPosting` that the page describes for search engines. */
async function structuredData(
    page: Page,
): Promise<Record<string, unknown> | null> {
    const scripts = await page
        .locator('script[type="application/ld+json"]')
        .allTextContents();

    for (const script of scripts) {
        try {
            const data = JSON.parse(script) as unknown;
            const graph = isObject(data) ? data['@graph'] : undefined;
            const posting = [...list(data), ...list(graph)].find(
                (item) => isObject(item) && item['@type'] === 'JobPosting',
            );

            if (isObject(posting)) {
                return posting;
            }
        } catch {
            // Not JSON.
        }
    }

    return null;
}

function placeOf(
    place: unknown,
): string | { address: Record<string, string | null> } | null {
    const address = isObject(place) ? place['address'] : place;

    if (!isObject(address)) {
        return text(address);
    }

    return {
        address: {
            addressLocality: text(address['addressLocality']),
            addressRegion: text(address['addressRegion']),
            addressCountry: text(nameOf(address['addressCountry'])),
        },
    };
}

function jobIdOf(link: string, base?: string): string | null {
    if (!URL.canParse(link, base)) {
        return null;
    }

    const { pathname } = new URL(link, base);

    return (
        /\/jobs\/view\/(?:[^/]*-)?([1-9]\d{0,19})\/?$/.exec(pathname)?.[1] ??
        null
    );
}

async function textOf(page: Page, selector: string): Promise<string | null> {
    return text((await page.locator(selector).allInnerTexts())[0]);
}

async function htmlOf(page: Page, selector: string): Promise<string | null> {
    const element = page.locator(selector);

    return (await element.count()) > 0 ? element.first().innerHTML() : null;
}

function nameOf(value: unknown): unknown {
    return isObject(value) ? value['name'] : value;
}

function text(value: unknown, max = MAX_TEXT): string | null {
    const trimmed = typeof value === 'string' ? value.trim() : '';

    return trimmed === '' ? null : trimmed.slice(0, max);
}

function list(value: unknown): unknown[] {
    return value === undefined || value === null ? [] : [value].flat();
}

function isObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}
