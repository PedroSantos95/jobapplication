/// <reference lib="dom" />
// For the functions that run in the page.
import { setTimeout as sleep } from 'node:timers/promises';
import type { Locator, Page } from 'playwright-core';
import { isAllowedAddress } from '../browser/browser.ts';
import { BrowserError } from '../browser/errors.ts';
import type { BrowserWork } from '../browser/tasks.ts';
import { normalized } from './answers.ts';
import type { Source } from './answers.ts';
import { certainAnswer } from './certain.ts';
import type { Facts } from './certain.ts';
import {
    attachFile,
    fillField,
    readFields,
    readOtherQuestions,
} from './fields.ts';
import type { Field, FileField, Layout } from './fields.ts';
import type { FormService } from './services.ts';
import type { FormSites } from './tasks.ts';

type FileName = 'cv' | 'letter';

/** `fill_form/v1/input.json` */
type Input = Facts & {
    url: string;
    files: Record<FileName, { name: string; content: string }>;
};

type Outcome =
    | 'filled'
    | 'captcha'
    | 'account_required'
    | 'job_closed'
    | 'form_not_found';

/** `fill_form/v1/result.json`. It never says what was written. */
type Result = {
    outcome: Outcome;
    service: FormService['name'] | null;
    captcha: boolean;
    files: FileName[];
    filled: { question: string; source: Source }[];
    left: { question: string; required: boolean }[];
};

const LETTER = /cover letter|carta/i;
const CV = /resume|résumé|\bcv\b|curr[ií]cul/i;

/** It reads a file to write in the form, and does not keep it. */
const READS_FILE = /auto-?fill|autocomplete|parse|preench/i;
const CAPTCHA =
    'iframe[src*="captcha" i], iframe[title*="captcha" i], iframe[src*="challenges.cloudflare.com"]';
const PASSWORD = 'input[type=password]';
const MAX_LISTED = 100;
const ACTION_MS = 5_000;

/** Where the address of a task may go, and whose form it is. */
export function siteOf(
    input: Record<string, unknown>,
    { services }: Pick<FormSites, 'services'>,
): { url: URL; hosts: string[]; service: FormService | null } {
    const url = new URL(String(input['url']));

    // Nothing personal goes over HTTP, except to this computer in tests.
    if (!isAllowedAddress(url.href, [url.hostname])) {
        url.protocol = 'https:';
    }

    const service =
        services.find(({ hosts }) => hosts.includes(url.hostname)) ?? null;

    return {
        url,
        hosts: service?.hosts ?? [url.hostname.replace(/^www\./, '')],
        service,
    };
}

/**
 * Open the form of a job, attach the approved files and write what is certain.
 * It never presses a button of the page: the window stays for the person, who
 * checks the form, answers what is left and submits it.
 */
export async function fillForm(
    input: Record<string, unknown>,
    work: BrowserWork,
    sites: FormSites,
): Promise<Result> {
    const { url, service } = siteOf(input, sites);
    const job = service?.jobOf(url) ?? null;
    const ended = (outcome: Outcome): Result => ({
        outcome,
        service: service?.name ?? null,
        captcha: outcome === 'captcha',
        files: [],
        filled: [],
        left: [],
    });

    if (service !== null && job === null) {
        return ended('form_not_found');
    }

    const window = await work.open();
    const page = await window.page();
    page.setDefaultTimeout(ACTION_MS);
    const status = await window.visit(
        page,
        (service?.formPage(url) ?? url).href,
    );

    if (status === 404 || status === 410) {
        return ended('job_closed');
    }

    const { hosts } = siteOf(input, sites);

    /** Asked again before each thing that goes in the page. */
    const isExpected = () =>
        page.url() !== 'about:blank' &&
        isAllowedAddress(page.url(), hosts) &&
        (service === null || service.jobOf(new URL(page.url())) === job);
    const found = await findForm(page, service, sites, work.signal, isExpected);

    if (typeof found === 'string') {
        if (found === 'captcha' || found === 'account_required') {
            work.leaveOpen();
        }

        return ended(found);
    }

    const result = await new Filling(
        page,
        found,
        input as unknown as Input,
        service?.layout ?? null,
        sites,
        work.signal,
        isExpected,
    ).run();
    const captcha = await showsCaptcha(page);
    work.leaveOpen();

    return { ...ended('filled'), ...result, captcha };
}

class Filling {
    private readonly page: Page;
    private readonly form: Locator;
    private readonly input: Input;
    private readonly layout: Layout | null;
    private readonly sites: FormSites;
    private readonly signal: AbortSignal;
    private readonly isExpected: () => boolean;
    private readonly filled = new Map<
        string,
        { field: Field; asked: string[]; shown: string[]; source: Source }
    >();
    private readonly left = new Map<string, Result['left'][number]>();

    constructor(
        page: Page,
        form: Locator,
        input: Input,
        layout: Layout | null,
        sites: FormSites,
        signal: AbortSignal,
        isExpected: () => boolean,
    ) {
        this.page = page;
        this.form = form;
        this.input = input;
        this.layout = layout;
        this.sites = sites;
        this.signal = signal;
        this.isExpected = isExpected;
    }

    async run(): Promise<Pick<Result, 'files' | 'filled' | 'left'>> {
        // First, because some pages read the CV and write in the form.
        const files = await this.attachFiles();

        if (files.length > 0) {
            await this.settle(this.sites.readsFileMs);
        }

        await this.fillFields();
        await this.settle();
        // What came late, such as after the last answer.
        await this.fillFields();
        await this.checkFilled();

        if (this.layout !== null) {
            for (const other of await readOtherQuestions(
                this.form,
                this.layout,
            )) {
                this.leave(`other ${normalized(other.question)}`, other);
            }
        }

        return {
            files,
            filled: [...this.filled.values()]
                .slice(0, MAX_LISTED)
                .map(({ field: { question }, source }) => ({
                    question,
                    source,
                })),
            left: [...this.left.values()].slice(0, MAX_LISTED),
        };
    }

    /** Each file goes in the only field that asks for it by name. */
    private async attachFiles(): Promise<FileName[]> {
        const { files } = await readFields(this.form, this.layout);
        const fields = files.filter(({ label }) => !READS_FILE.test(label));
        const attached: FileName[] = [];

        for (const field of fields) {
            const name = documentOf(field);
            const isOnly =
                fields.filter((other) => documentOf(other) === name).length ===
                1;

            if (
                name !== null &&
                isOnly &&
                takesPdf(field) &&
                (await this.attach(field, name))
            ) {
                attached.push(name);
            } else {
                this.leave(`file ${field.at}`, {
                    question: field.label,
                    required: field.required,
                });
            }
        }

        return attached;
    }

    private async attach(field: FileField, name: FileName): Promise<boolean> {
        const file = this.input.files[name];

        // Attaching one may change what comes after it.
        const now = (await readFields(this.form, this.layout)).files.filter(
            ({ label }) => label === field.label,
        );

        if (now.length !== 1) {
            return false;
        }

        this.ensureExpected();

        return (
            (await this.attempt(async () => {
                const before = await this.countOf(file.name);
                await attachFile(this.form, now[0]!, file);
                const end = Date.now() + ACTION_MS;

                // Kept in the field, or taken by the page, which shows it.
                while (Date.now() < end) {
                    if (
                        (await this.isIn(file.name)) ||
                        (await this.countOf(file.name)) > before
                    ) {
                        return true;
                    }

                    await this.wait(this.sites.lookEveryMs);
                }

                return false;
            })) ?? false
        );
    }

    private countOf(text: string): Promise<number> {
        return this.form.getByText(text).count();
    }

    private isIn(name: string): Promise<boolean> {
        return this.form
            .locator('input[type=file]')
            .evaluateAll(
                (inputs, name) =>
                    inputs.some((input) =>
                        Array.from(
                            (input as HTMLInputElement).files ?? [],
                        ).some((file) => file.name === name),
                    ),
                name,
            );
    }

    /** An answer may bring more questions, so it looks until none is new. */
    private async fillFields(): Promise<void> {
        for (;;) {
            const fields = await this.read();
            const next = fields.find((field) => {
                const key = keyOf(field);

                return !this.filled.has(key) && !this.left.has(key);
            });

            if (next === undefined) {
                return;
            }

            const key = keyOf(next);
            const isOnly =
                fields.filter((field) => keyOf(field) === key).length === 1;
            const answer = isOnly
                ? certainAnswer(next, fields, this.input)
                : null;
            const shown =
                answer && (await this.write(next, answer.values.slice()));

            if (answer !== null && shown !== null) {
                this.filled.set(key, {
                    field: next,
                    asked: answer.values,
                    shown,
                    source: answer.source,
                });

                continue;
            }

            // Nobody agreed to what the page ticked by itself.
            if (isOnly && next.kind === 'agreement' && next.values.length > 0) {
                await this.write(next, []);
            }

            this.leave(key, next);
        }
    }

    /** The page may have written over an answer, such as from the CV. */
    private async checkFilled(): Promise<void> {
        for (const [key, { asked, shown }] of this.filled) {
            const now = (await this.read()).find(
                (field) => keyOf(field) === key,
            );

            if (now === undefined || same(now.values, shown)) {
                continue;
            }

            if ((await this.write(now, asked)) === null) {
                this.filled.delete(key);
                this.leave(key, now);
            }
        }
    }

    /** What a person sees. The rest is there to catch programs. */
    private async read(): Promise<Field[]> {
        return (await readFields(this.form, this.layout)).fields.filter(
            ({ hidden }) => !hidden,
        );
    }

    private async write(
        field: Field,
        values: string[],
    ): Promise<string[] | null> {
        this.ensureExpected();

        return this.attempt(() =>
            fillField(this.form, field, values, this.layout),
        );
    }

    /** One field that does not work is left for the person. */
    private async attempt<T>(action: () => Promise<T>): Promise<T | null> {
        try {
            return await action();
        } catch (error) {
            this.signal.throwIfAborted();

            if (this.page.isClosed()) {
                throw error;
            }

            return null;
        }
    }

    private leave(key: string, { question, required }: LeftQuestion): void {
        this.left.set(key, { question, required });
    }

    private ensureExpected(): void {
        if (!this.isExpected()) {
            throw new BrowserError('address_not_allowed');
        }
    }

    private async settle(atLeastMs = 0): Promise<void> {
        await settle(this.page, this.sites, this.signal, atLeastMs);
    }

    private async wait(ms: number): Promise<void> {
        await sleep(ms, undefined, { signal: this.signal });
    }
}

type LeftQuestion = Pick<Field, 'question' | 'required'>;

/** The form once it stopped changing, or why there is none. */
async function findForm(
    page: Page,
    service: FormService | null,
    sites: FormSites,
    signal: AbortSignal,
    isExpected: () => boolean,
): Promise<Locator | Exclude<Outcome, 'filled' | 'job_closed'>> {
    const found = await settle(page, sites, signal, sites.pageMs, async () =>
        isExpected() ? look(page, service) : null,
    );

    if (found !== null) {
        return found.form;
    }

    if (page.url() === 'about:blank') {
        throw new BrowserError('address_not_allowed');
    }

    return (await showsCaptcha(page))
        ? 'captcha'
        : (await page.locator(PASSWORD).filter({ visible: true }).count()) > 0
          ? 'account_required'
          : 'form_not_found';
}

/**
 * What `seen` finds in the page, once the page loaded and stopped changing.
 * It is given `waitMs` to find something. A page that never settles is taken
 * as it is after `lateMs` more.
 */
async function settle<T extends { fields: string }>(
    page: Page,
    { lookEveryMs, stillMs, lateMs }: FormSites,
    signal: AbortSignal,
    waitMs: number,
    seen: () => Promise<T | null> = () => Promise.resolve(null),
): Promise<T | null> {
    const start = Date.now();
    const end = start + waitMs + lateMs;
    let found: T | null = null;
    let last: string | null = null;
    let since = start;

    const lookNow = async () => {
        try {
            const something = await seen();
            const state = await page.evaluate(() =>
                document.readyState === 'complete'
                    ? `${location.href} ${document.querySelectorAll('*').length}`
                    : null,
            );

            return { something, state };
        } catch (error) {
            if (page.isClosed()) {
                throw error;
            }

            // Another page is taking its place.
            return null;
        }
    };

    while (Date.now() < end) {
        // A page that does not answer must not hold the task.
        const now = await Promise.race([
            lookNow(),
            sleep(Math.max(0, end - Date.now()), null, { signal, ref: false }),
        ]);
        const state =
            now === null || now.state === null
                ? null
                : `${now.state} ${now.something?.fields ?? ''}`;
        found = now?.something ?? null;

        if (state === null || state !== last) {
            last = state;
            since = Date.now();
        } else if (
            Date.now() - since >= stillMs &&
            (found !== null || Date.now() - start >= waitMs)
        ) {
            break;
        }

        await sleep(lookEveryMs, undefined, { signal });
    }

    return found;
}

async function look(
    page: Page,
    service: FormService | null,
): Promise<{ form: Locator; fields: string } | null> {
    const form =
        service === null
            ? await onlyApplicationForm(page)
            : page.locator(service.form).filter({ visible: true }).first();

    if (form === null || (await form.count()) === 0) {
        return null;
    }

    // One that also makes an account is for the person.
    if ((await form.locator(PASSWORD).count()) > 0) {
        return null;
    }

    const { fields, files } = await readFields(form, service?.layout ?? null);

    return fields.length + files.length === 0
        ? null
        : { form, fields: JSON.stringify([fields.map(keyOf), files]) };
}

/**
 * On a site nobody described: the only form that takes a file, or that asks
 * for an email and more than a newsletter would.
 */
async function onlyApplicationForm(page: Page): Promise<Locator | null> {
    const forms = page.locator('form').filter({ visible: true });
    const applies = await forms.evaluateAll((elements) =>
        elements.map((form) => {
            const seen = Array.from(
                form.querySelectorAll<HTMLInputElement>(
                    'input, select, textarea',
                ),
            ).filter(
                (field) =>
                    field.getClientRects().length > 0 &&
                    !['submit', 'button', 'hidden'].includes(field.type),
            );

            return (
                form.querySelector('input[type=file]') !== null ||
                (seen.length >= 4 && seen.some(({ type }) => type === 'email'))
            );
        }),
    );

    return applies.filter(Boolean).length === 1
        ? forms.nth(applies.indexOf(true))
        : null;
}

/** One to solve, and not the small sign of one that works by itself. */
async function showsCaptcha(page: Page): Promise<boolean> {
    const frames = page.locator(CAPTCHA).filter({ visible: true });

    return frames.evaluateAll((elements) =>
        elements.some((frame) => {
            const { width, height } = frame.getBoundingClientRect();

            return (
                width > 100 &&
                height > 60 &&
                !(frame as HTMLIFrameElement).src.includes('size=invisible')
            );
        }),
    );
}

function documentOf({ label }: FileField): FileName | null {
    const [letter, cv] = [LETTER.test(label), CV.test(label)];

    // A field for both does not say which.
    return letter === cv ? null : letter ? 'letter' : 'cv';
}

function takesPdf({ accept = '' }: FileField): boolean {
    return (
        accept.trim() === '' ||
        /\.pdf\b|application\/(pdf|\*)|\*\/\*/i.test(accept)
    );
}

function same(one: string[], other: string[]): boolean {
    return JSON.stringify(one) === JSON.stringify(other);
}

function keyOf({ kind, question, at }: Field): string {
    return `${kind} ${question === '' ? at[0] : normalized(question)}`;
}
