import { setTimeout as sleep } from 'node:timers/promises';
import type { Locator, Page } from 'playwright-core';
import type { BrowserWindow } from '../browser/browser.ts';
import { BrowserError } from '../browser/errors.ts';
import type { BrowserWork } from '../browser/tasks.ts';
import {
    answerFor,
    isCountryCode,
    isPhone,
    normalized,
    withoutCountryCode,
} from '../forms/answers.ts';
import type { Known, Source } from '../forms/answers.ts';
import { attachFile, fillField, readFields } from '../forms/fields.ts';
import type { Field, FileField, Kind } from '../forms/fields.ts';
import { isPageOf, isPublicJobPage } from './jobs.ts';
import {
    checkLinkedIn,
    LinkedInBlocked,
    openLinkedIn,
    unlessBlocked,
    watch,
} from './pages.ts';
import type { View } from './pages.ts';
import type { LinkedInSite } from './tasks.ts';

/** `linkedin_apply/v1/input.json` */
type Input = Known & {
    job_id: string;
    submit: boolean;
    files: Record<FileName, { name: string; content: string }>;
};

type FileName = 'cv' | 'letter';

/** `linkedin_apply/v1/part.json` */
type Filled = {
    question: string;
    kind: Kind;
    values: string[];
    source: Source;
};

type Question = {
    question: string;
    kind: Kind;
    options: string[];
    required: boolean;
    max_length: number | null;
    suggestion: string[];
    refused: boolean;
};

/** `linkedin_apply/v1/result.json` */
type Result = {
    outcome:
        | 'sent'
        | 'review'
        | 'questions'
        | 'job_closed'
        | 'already_applied'
        | 'no_easy_apply'
        | 'unsupported_form';
    questions: Question[];
};

/*
 * How the job page and its form look to a person with a session. Written
 * without opening LinkedIn, so check them in the first real application.
 */
const EASY_APPLY =
    /^(easy apply|candidatura (simplificada|fácil)|candidatar-me facilmente)/i;
const APPLY = /^(apply|candidatar-me|candidatar-se|candidate-se)/i;
const CLOSED =
    /^(no longer accepting applications|já não (aceita|está a aceitar) candidaturas|não aceita mais candidaturas)/i;
const APPLIED =
    /^(applied( \S.*ago| on .*)?|application (submitted|sent)|candidatou-se.*|candidatura enviada.*)$/i;
const FORM = '[role=dialog]:has(form)';
const SUBMIT = /^(submit application|enviar candidatura)$/i;
const NEXT =
    /^(next|continue|continue to next step|review|review your application|seguinte|avançar|continuar|continuar para o próximo passo|rever|rever a sua candidatura)$/i;
const SENT =
    /(application (was )?sent|your application was (sent|submitted)|candidatura (foi )?enviada)/i;
const LETTER = /cover letter|carta/i;
const CV = /resume|résumé|\bcv\b|curr[ií]cul/i;

const MAX_STEPS = 20;
const MAX_QUESTIONS = 100;
const MAX_OPTIONS = 300;

/** Something the helper cannot fill in. The person applies by hand. */
class UnsupportedForm extends Error {}

/**
 * Fill in the application form of a job, from the start. Whatever is not
 * certain stops it with questions, before anything is submitted. After the
 * final click it only says `sent` when LinkedIn does: otherwise it throws,
 * LinkedIn work pauses and the web app asks the person to check.
 */
export async function applyToJob(
    input: Record<string, unknown>,
    work: BrowserWork,
    site: LinkedInSite,
): Promise<Result> {
    const window = await work.open();
    const view: View = {
        page: await window.page(),
        session: 'with_session',
        isExpected: showsJob,
        site,
        signal: work.signal,
    };

    try {
        return await unlessBlocked(view, () =>
            apply(input as unknown as Input, window, view, work, site),
        );
    } catch (error) {
        if (error instanceof UnsupportedForm) {
            return ended('unsupported_form');
        }

        throw error;
    }
}

async function apply(
    application: Input,
    window: BrowserWindow,
    view: View,
    work: BrowserWork,
    site: LinkedInSite,
): Promise<Result> {
    const { page } = view;
    const status = await openLinkedIn(
        window,
        page,
        `${site.origin}/jobs/view/${application.job_id}`,
        'with_session',
        showsJob,
    );

    if (status === 404 || status === 410) {
        return ended('job_closed');
    }

    if (await isPublicJobPage(page)) {
        throw new LinkedInBlocked('signed_out');
    }

    if (!isPageOf(application.job_id, page)) {
        await watch(view);

        return ended('job_closed');
    }

    const button = await findButton(page, site, work.signal);

    if (typeof button === 'string') {
        return ended(button);
    }

    await button.click();
    const form = page.locator(FORM).filter({ visible: true }).last();

    if (!(await watch(view, () => form.isVisible(), site.pageMs))) {
        throw new UnsupportedForm();
    }

    await checkLinkedIn(page, 'with_session', showsJob);

    return new Form(view, form, application, work, site).complete();
}

class Form {
    private readonly view: View;
    private readonly page: Page;
    private readonly form: Locator;
    private readonly input: Input;
    private readonly work: BrowserWork;
    private readonly site: LinkedInSite;
    private readonly filled: Filled[] = [];
    private readonly attached = new Set<FileName>();

    constructor(
        view: View,
        form: Locator,
        input: Input,
        work: BrowserWork,
        site: LinkedInSite,
    ) {
        this.view = view;
        this.page = view.page;
        this.form = form;
        this.input = input;
        this.work = work;
        this.site = site;
    }

    async complete(): Promise<Result> {
        for (let step = 1; step <= MAX_STEPS; step++) {
            const { questions, filled } = await this.fillStep();

            if (questions.length > 0) {
                return asking(questions);
            }

            this.filled.push(...filled);
            const submit = this.button(SUBMIT);

            if ((await submit.count()) === 1) {
                return this.finish(submit);
            }

            const refused = await this.goOn();

            if (refused.length > 0) {
                return asking(refused);
            }
        }

        throw new UnsupportedForm();
    }

    /**
     * Fill in what is certain. An answer may bring more questions, so it looks
     * again until there is nothing new.
     */
    private async fillStep(): Promise<{
        questions: Field[];
        filled: Filled[];
    }> {
        const filled = new Map<string, Filled>();
        const questions = new Map<string, Field>();
        const attached = new Set<string>();

        for (;;) {
            const { fields, files } = await readFields(this.form);
            const names = fields.map((field) => keyOf(field));

            // Two with the same words cannot be told apart.
            if (new Set(names).size !== names.length) {
                throw new UnsupportedForm();
            }

            const file = files.find(
                ({ label, at }) => !attached.has(`${at} ${label}`),
            );

            if (file !== undefined) {
                attached.add(`${file.at} ${file.label}`);
                await this.attach(file, files);

                continue;
            }

            const field = fields.find((candidate) => {
                const key = keyOf(candidate);

                return !filled.has(key) && !questions.has(key);
            });

            if (field === undefined) {
                return {
                    questions: [...questions.values()],
                    filled: [...filled.values()],
                };
            }

            const answer = this.answerTo(field, fields);

            if (answer === null) {
                questions.set(keyOf(field), field);

                continue;
            }

            const values = await fillField(this.form, field, answer.values);

            if (values === null) {
                throw new UnsupportedForm();
            }

            const { question, kind } = field;
            const { source } = answer;
            filled.set(keyOf(field), { question, kind, values, source });
        }
    }

    /** Null when only the person can say. */
    private answerTo(
        field: Field,
        fields: Field[],
    ): Pick<Filled, 'values' | 'source'> | null {
        const answer = answerFor(field, this.input);

        if (answer !== null) {
            return answer.source === 'profile' &&
                isPhone(field) &&
                fields.some(isCountryCode)
                ? { ...answer, values: answer.values.map(withoutCountryCode) }
                : answer;
        }

        // Extras that LinkedIn ticks by itself, such as following the company.
        if (field.kind === 'agreement' && !field.required) {
            return { values: [], source: 'blank' };
        }

        // What the page suggests was not confirmed by anyone.
        if (!field.required && field.values.length === 0) {
            return { values: [], source: 'blank' };
        }

        if (
            field.question === '' ||
            field.control === 'other' ||
            field.options.length > MAX_OPTIONS ||
            field.options.some((option) => option === '')
        ) {
            throw new UnsupportedForm();
        }

        return null;
    }

    private async attach(file: FileField, files: FileField[]): Promise<void> {
        const name: FileName | null = LETTER.test(file.label)
            ? 'letter'
            : CV.test(file.label) || (files.length === 1 && file.label === '')
              ? 'cv'
              : null;

        if (name === null) {
            if (file.required) {
                throw new UnsupportedForm();
            }

            return;
        }

        const document = this.input.files[name];
        await attachFile(this.form, file, document);

        // LinkedIn lists the files of the person, and this one has to be in it.
        await appears(
            this.form.getByText(document.name).first(),
            this.site.pageMs,
        );
        this.attached.add(name);
    }

    /** To the next step. Returns the questions the page did not accept. */
    private async goOn(): Promise<Field[]> {
        const next = this.button(NEXT);

        if ((await next.count()) !== 1) {
            throw new UnsupportedForm();
        }

        const before = await this.signature();
        await next.click();
        const end = Date.now() + this.site.pageMs;

        while (Date.now() < end) {
            await sleep(this.site.lookEveryMs, undefined, {
                signal: this.work.signal,
            });
            await checkLinkedIn(this.page, 'with_session', showsJob);
            const { fields } = await readFields(this.form);
            const refused = fields.filter((field) => field.refused);

            if (refused.length > 0) {
                return refused;
            }

            if ((await this.signature()) !== before) {
                return [];
            }
        }

        throw new UnsupportedForm();
    }

    private async finish(submit: Locator): Promise<Result> {
        if (!this.attached.has('cv')) {
            throw new UnsupportedForm();
        }

        await this.work.keep({
            files: [...this.attached],
            fields: this.filled.filter(({ question }) => question !== ''),
        });

        if (!this.input.submit) {
            return ended('review');
        }

        await checkLinkedIn(this.page, 'with_session', showsJob);

        // Everything that may fail comes before the point of no return.
        await submit.click({ trial: true });
        await this.work.beforeSubmitting();
        this.work.signal.throwIfAborted();

        try {
            await submit.click({ noWaitAfter: true });
        } catch (error) {
            // It may have clicked all the same. The page says more.
            if (this.page.isClosed()) {
                throw error;
            }
        }

        if (
            await watch(
                this.view,
                () => this.isConfirmed(),
                this.site.confirmMs,
            )
        ) {
            return ended('sent');
        }

        // The web app knows that it may have been sent. Nothing says why it is
        // not known, so nothing else is done on LinkedIn until the person looks.
        throw new LinkedInBlocked('unconfirmed');
    }

    private async isConfirmed(): Promise<boolean> {
        const said = await this.page
            .locator('[role=dialog], [role=alert], [role=status]')
            .filter({ visible: true })
            .locator('h1, h2, h3, p, span')
            .allInnerTexts();

        return (
            said.some((text) => SENT.test(text)) &&
            (await this.button(SUBMIT).count()) === 0
        );
    }

    /** By its name for screen readers, or by its text. */
    private button(name: RegExp): Locator {
        return this.form.getByRole('button', { name });
    }

    /** Changes with the step, and not with what is in the fields. */
    private async signature(): Promise<string> {
        const { fields, files } = await readFields(this.form);
        const headings = await this.form
            .locator('h1, h2, h3, h4')
            .allInnerTexts();

        return JSON.stringify([
            headings,
            fields.map((field) => keyOf(field)),
            files.map(({ label }) => label),
            await this.button(SUBMIT).count(),
            await this.form
                .locator('progress, [role=progressbar]')
                .evaluateAll((bars) =>
                    bars.map(
                        (bar) =>
                            bar.getAttribute('aria-valuenow') ??
                            bar.getAttribute('value'),
                    ),
                ),
        ]);
    }
}

/** The button of the form, or why there is none. */
async function findButton(
    page: Page,
    site: LinkedInSite,
    signal: AbortSignal,
): Promise<Locator | 'job_closed' | 'already_applied' | 'no_easy_apply'> {
    const button = (name: RegExp) =>
        page
            .locator('main')
            .getByRole('button', { name })
            .filter({ visible: true })
            .first();
    const link = page
        .locator('main')
        .getByRole('link', { name: APPLY })
        .filter({ visible: true });
    const notice = (text: RegExp) =>
        page.locator('main').getByText(text).filter({ visible: true });
    const end = Date.now() + site.pageMs;

    while (Date.now() < end) {
        await checkLinkedIn(page, 'with_session', showsJob);

        if ((await notice(CLOSED).count()) > 0) {
            return 'job_closed';
        }

        if ((await button(EASY_APPLY).count()) > 0) {
            return button(EASY_APPLY);
        }

        if ((await notice(APPLIED).count()) > 0) {
            return 'already_applied';
        }

        if ((await button(APPLY).count()) > 0 || (await link.count()) > 0) {
            return 'no_easy_apply';
        }

        await sleep(site.lookEveryMs, undefined, { signal });
    }

    throw new BrowserError('page_not_recognized');
}

/** Headings of a job and of a form are the words of a company. */
async function showsJob(page: Page): Promise<boolean> {
    return (
        new URL(page.url()).pathname.startsWith('/jobs/view/') &&
        (await page.locator('main').count()) > 0
    );
}

async function appears(element: Locator, timeout: number): Promise<void> {
    try {
        await element.waitFor({ timeout });
    } catch {
        throw new UnsupportedForm();
    }
}

function asking(fields: Field[]): Result {
    if (fields.length > MAX_QUESTIONS) {
        throw new UnsupportedForm();
    }

    return {
        outcome: 'questions',
        questions: fields.map((field) => ({
            question: field.question,
            kind: field.kind,
            options: field.options,
            required:
                field.required ||
                field.refused ||
                // Nothing takes the mark off again.
                (field.kind === 'choice' && field.control === 'boxes'),
            max_length: field.maxLength,
            suggestion: field.values,
            refused: field.refused,
        })),
    };
}

function ended(outcome: Result['outcome']): Result {
    return { outcome, questions: [] };
}

function keyOf({ kind, question, at }: Field): string {
    return `${kind} ${question === '' ? at[0] : normalized(question)}`;
}
