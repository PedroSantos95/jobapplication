import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import type { TestContext } from 'node:test';
import type { Page } from 'playwright-core';
import type { BrowserWindow } from '../src/browser/browser.ts';
import { browserTasks } from '../src/browser/tasks.ts';
import { certainAnswer, isSensitive } from '../src/forms/certain.ts';
import type { Facts } from '../src/forms/certain.ts';
import type { Field } from '../src/forms/fields.ts';
import { siteOf } from '../src/forms/fill.ts';
import { formServices } from '../src/forms/services.ts';
import type { FormService } from '../src/forms/services.ts';
import { formSites, formTasks } from '../src/forms/tasks.ts';
import { setUpBrowser, task } from './fixtures/browser.ts';
import { JOB_ID, startFakeForms } from './fixtures/fake-forms.ts';
import { until } from './fixtures/helpers.ts';

const base64 = (text: string) => Buffer.from(text).toString('base64');
const facts: Facts = {
    contact: {
        name: 'Ana Exemplo',
        email: 'ana@example.com',
        phone: '+351 210 000 000',
        location: 'Lisboa',
    },
    links: [
        { label: 'LinkedIn', url: 'https://www.linkedin.com/in/ana-exemplo' },
        { label: 'Código', url: 'https://github.com/ana-exemplo' },
        { label: 'Portefólio', url: 'https://example.com/ana' },
    ],
    saved_answers: [
        {
            question: 'Tem disponibilidade para viajar?',
            kind: 'text',
            values: ['Sim, até uma semana por mês.'],
        },
        { question: 'Tem carta de condução', kind: 'text', values: ['Sim'] },
        { question: 'Gender', kind: 'text', values: ['Female'] },
        {
            question: 'I have read the privacy notice',
            kind: 'text',
            values: ['Sim'],
        },
    ],
};
const files = {
    cv: { name: 'CV Ana Exemplo.pdf', content: base64('%PDF cv sintético') },
    letter: { name: 'Carta Ana.pdf', content: base64('%PDF carta sintética') },
};

type Result = {
    outcome: string;
    service: string | null;
    captcha: boolean;
    files: string[];
    filled: { question: string; source: string }[];
    left: { question: string; required: boolean }[];
};

async function setUp(
    context: TestContext,
    name: FormService['name'] | null,
    pageMs = 20_000,
) {
    const browser = await setUpBrowser(context);
    const site = await startFakeForms();
    const windows: BrowserWindow[] = [];
    const open = browser.browsers.open.bind(browser.browsers);
    browser.browsers.open = async (...args) => {
        const window = await open(...args);
        windows.push(window);

        return window;
    };
    context.after(() => {
        // Whatever the test was about, nothing may ever be submitted.
        assert.deepEqual(site.submitted, []);
        site.close();
    });
    const fill = (path: string) =>
        task('fill_form', {
            input: { ...facts, files, url: `${site.origin}${path}` },
            // It has nothing to do with LinkedIn.
            linkedin_enabled: false,
        });
    const { app } = browser;

    return {
        ...browser,
        fill,
        site,
        windows,
        run: async (...paths: string[]) => {
            const services = formServices
                .filter((service) => service.name === name)
                .map((service) => ({ ...service, hosts: ['127.0.0.1'] }));
            const stop = browser.start(
                paths.map(fill),
                formTasks({
                    services,
                    pageMs,
                    lookEveryMs: 50,
                    readsFileMs: 200,
                    stillMs: 250,
                    lateMs: 5_000,
                }),
            );
            await until(
                () => app.of('result').length + app.of('stop').length > 0,
                'the end',
            );

            return stop;
        },
        result: () => app.of('result')[0]?.body['result'] as Result | undefined,
        stopped: () => app.of('stop')[0]?.body['error_code'],
        page: (): Promise<Page> => windows[0]!.page(),
    };
}

const value = (page: Page, selector: string) =>
    page.locator(selector).inputValue();
const questions = (list: { question: string }[] = []) =>
    list.map(({ question }) => question);

await test('a Greenhouse form is filled in and stays open for the person', async (context) => {
    const { app, browsers, page, result, run, windows } = await setUp(
        context,
        'greenhouse',
    );
    const stop = await run('/empresa/jobs/123');
    const { filled, left, ...rest } = result()!;

    assert.deepEqual(rest, {
        outcome: 'filled',
        service: 'greenhouse',
        captcha: false,
        files: ['cv', 'letter'],
    });
    assert.deepEqual(questions(filled), [
        'First Name',
        'Last Name',
        'Email',
        'Phone',
        'Location (City)',
        'LinkedIn Profile',
        'Tem disponibilidade para viajar?',
        'Tem carta de condução?',
    ]);
    assert.deepEqual(left, [
        { question: 'Why do you want to work here?', required: true },
        { question: 'I have read the privacy notice', required: true },
        { question: 'Gender', required: false },
        {
            question: 'Guardem os meus dados para outras vagas',
            required: false,
        },
    ]);

    const form = await page();
    assert.equal(await value(form, '#first_name'), 'Ana');
    assert.equal(await value(form, '#last_name'), 'Exemplo');
    assert.equal(await value(form, '#phone'), '+351 210 000 000');
    assert.equal(await value(form, '#question_3'), '');
    assert.deepEqual(
        await form.locator('.select__single-value').allInnerTexts(),
        ['Lisboa, Portugal', 'Sim'],
    );
    // What the page had ticked by itself.
    assert.equal(await form.locator('#news').isChecked(), false);
    assert.deepEqual(
        await form
            .locator('input[type=file]')
            .evaluateAll((inputs) =>
                inputs.map(
                    (input) => (input as HTMLInputElement).files?.[0]?.name,
                ),
            ),
        [files.cv.name, files.letter.name],
    );

    // No other form until the person closes this one.
    await until(() => browsers.isLeftOpen('general'), 'the window to stay');
    const asked = app.of('next').length;
    await until(() => app.of('next').length > asked + 1, 'another request');
    assert.equal(
        'fill_form' in (app.of('next').at(-1)!.body['versions'] as object),
        false,
    );
    assert.equal(windows[0]!.isClosed, false);
    await form.close();
    await until(
        () =>
            'fill_form' in (app.of('next').at(-1)!.body['versions'] as object),
        'more forms',
    );

    await stop();
});

await test('the window closes with the helper', async (context) => {
    const { browsers, run, windows } = await setUp(context, 'greenhouse');
    const stop = await run('/empresa/jobs/123');
    await until(() => browsers.isLeftOpen('general'), 'the window to stay');
    await stop();

    assert.equal(windows[0]!.isClosed, true);
});

await test('a removed computer closes the window and deletes its profile', async (context) => {
    const { browsers, folder, run, windows } = await setUp(
        context,
        'greenhouse',
    );
    await run('/empresa/jobs/123');
    await until(() => browsers.isLeftOpen('general'), 'the window to stay');
    const profiles = join(folder, 'browser');
    assert.equal(existsSync(profiles), true);

    await browsers.forgetAll();

    assert.equal(windows[0]!.isClosed, true);
    assert.equal(existsSync(profiles), false);
});

await test('a window whose result was refused does not stay open', async (context) => {
    const { app, browsers, run, windows } = await setUp(context, 'greenhouse');
    app.answers['result'] = () => ({ status: 409 });
    await run('/empresa/jobs/123');
    await until(() => windows[0]!.isClosed, 'the window to close');

    assert.equal(browsers.isLeftOpen('general'), false);
});

await test('a Lever form keeps the facts over what the page read in the CV', async (context) => {
    const { page, result, run, site } = await setUp(context, 'lever');
    await run(`/empresa/${JOB_ID}?lever-source=x`);
    const { filled, left, files: attached, service } = result()!;

    assert.deepEqual([service, attached], ['lever', ['cv']]);
    assert.ok(site.visits.includes(`/empresa/${JOB_ID}/apply`));
    assert.deepEqual(questions(filled), [
        'Full name',
        'Email',
        'Phone',
        'Current location',
        'LinkedIn URL',
        'GitHub URL',
        'Portfolio URL',
        'Tem carta de condução?',
    ]);
    assert.deepEqual(left, [
        { question: 'Current company', required: false },
        { question: 'Quantos anos de experiência tem?', required: true },
        { question: 'Aceito a política de privacidade', required: false },
    ]);

    const form = await page();
    assert.equal(await value(form, '[name=name]'), 'Ana Exemplo');
    assert.equal(await form.locator('[name=c1]').first().isChecked(), true);
    assert.equal(await form.locator('[name=consent]').isChecked(), false);
});

await test('an Ashby form gets the CV once, and lists questions with buttons', async (context) => {
    const { page, result, run } = await setUp(context, 'ashby');
    await run(`/empresa/${JOB_ID}`);
    const { filled, left, files: attached, service } = result()!;

    assert.deepEqual([service, attached], ['ashby', ['cv']]);
    assert.deepEqual(questions(filled), ['Name', 'Email', 'GitHub']);
    assert.deepEqual(left, [
        { question: 'Trabalha bem em equipa?', required: true },
    ]);
    const form = await page();
    assert.equal(
        await form
            .locator('#auto')
            .evaluate((input) => (input as HTMLInputElement).files?.length),
        0,
    );
});

await test('on another site only certain fields that a person sees are filled in', async (context) => {
    const { page, result, run } = await setUp(context, null);
    await run('/carreiras');
    const { filled, left, files: attached, service } = result()!;

    assert.deepEqual([service, attached], [null, ['cv']]);
    assert.deepEqual(questions(filled), ['Nome', 'Email']);
    assert.deepEqual(questions(left), [
        'Outros documentos',
        'Contacto da referência',
        'GitHub',
        'Salário pretendido',
        'Data de nascimento',
        'Declaro que li os termos',
    ]);

    const form = await page();

    for (const trap of ['#t1', '#t2', '#r2', '#r3', '#s', '#d']) {
        assert.equal(await value(form, trap), '', trap);
    }

    assert.equal(await form.locator('#c').isChecked(), false);
});

await test('a CAPTCHA in the form is left for the person', async (context) => {
    const { result, run } = await setUp(context, 'greenhouse');
    await run('/empresa/jobs/124');

    assert.deepEqual([result()!.outcome, result()!.captcha], ['filled', true]);
});

for (const [path, outcome, stays] of [
    ['/verificar', 'captcha', true],
    ['/conta', 'account_required', true],
    ['/newsletter', 'form_not_found', false],
    ['/nada', 'job_closed', false],
] as const) {
    await test(`${path} ends with ${outcome}`, async (context) => {
        const { browsers, result, run, windows } = await setUp(
            context,
            null,
            2_000,
        );
        await run(path);
        assert.deepEqual(result(), {
            outcome,
            service: null,
            captcha: outcome === 'captcha',
            files: [],
            filled: [],
            left: [],
        });
        await until(
            () =>
                stays ? browsers.isLeftOpen('general') : windows[0]!.isClosed,
            'the window',
        );
    });
}

await test('a page of the service about something else gets nothing', async (context) => {
    // It goes to the list of jobs, which here also has a form.
    const { result, run } = await setUp(context, 'greenhouse', 2_000);
    await run('/empresa/jobs/999');

    assert.equal(result()!.outcome, 'form_not_found');
    assert.deepEqual(result()!.files, []);
});

await test('a redirect to another site stops before anything is filled in', async (context) => {
    const { result, run, stopped, windows } = await setUp(context, null);
    await run('/fora');

    assert.equal(result(), undefined);
    assert.equal(stopped(), 'address_not_allowed');
    await until(() => windows[0]!.isClosed, 'the window to close');
});

await test('a window never asks anything of some hosts, also with the person', async (context) => {
    const { browsers, site } = await setUp(context, null);
    const elsewhere = site.origin.replace('127.0.0.1', 'localhost');
    const stop = new AbortController();
    const window = await browsers.open('general', ['127.0.0.1'], stop.signal, [
        'localhost',
    ]);
    const page = await window.page();
    await window.visit(page, `${site.origin}/newsletter`);
    const before = site.visits.length;
    const ask = () =>
        page.evaluate(async (origin) => {
            const image = new Image();
            image.src = `${origin}/imagem`;
            await image.decode().catch(() => undefined);
            location.href = `${origin}/carreiras`;
        }, elsewhere);
    await ask();
    await page.waitForTimeout(300);
    assert.equal(site.visits.length, before);

    await window.visit(page, `${site.origin}/newsletter`);
    browsers.leave('general', window, stop.signal);
    await ask();
    await page.waitForTimeout(300);

    assert.equal(site.visits.length, before + 1);
    assert.equal(page.url(), `${site.origin}/newsletter`);
    stop.abort();
    await window.close();
});

await test('a form that is still loading is filled in only when complete', async (context) => {
    const { result, run } = await setUp(context, null);
    await run('/tarde');

    assert.equal(result()?.outcome, 'filled');
    assert.deepEqual(questions(result()?.filled), ['Email', 'Telefone']);
    assert.deepEqual(questions(result()?.left), ['Salário pretendido']);
    assert.deepEqual(result()?.files, ['cv']);
});

await test('a page that is still changing gets more time to show a CAPTCHA', async (context) => {
    const { result, run, windows } = await setUp(context, null, 300);
    await run('/verificar-tarde');

    assert.equal(result()?.outcome, 'captcha');
    assert.equal(windows[0]!.isClosed, false);
});

await test('a CAPTCHA that appears after the answers is still seen', async (context) => {
    const { result, run } = await setUp(context, 'greenhouse');
    await run('/empresa/jobs/125');

    assert.equal(result()?.outcome, 'filled');
    assert.equal(result()?.captcha, true);
});

await test('forms never open LinkedIn, and need no switch', () => {
    const { linkedIn, never, profile } = browserTasks['fill_form']![1]!;

    assert.equal(linkedIn, undefined);
    assert.equal(profile, 'general');
    assert.deepEqual(never, ['linkedin.com', 'lnkd.in']);
});

await test('each service is known by its address, and its job by the path', () => {
    for (const [address, name, job, form] of [
        [
            'https://job-boards.greenhouse.io/e/jobs/12?gh_src=a',
            'greenhouse',
            '12',
        ],
        [
            'https://boards.greenhouse.io/embed/job_app?for=e&token=12',
            'greenhouse',
            '12',
        ],
        ['https://boards.greenhouse.io/e', 'greenhouse', null],
        [
            `https://jobs.lever.co/e/${JOB_ID}`,
            'lever',
            JOB_ID,
            `https://jobs.lever.co/e/${JOB_ID}/apply`,
        ],
        [
            `https://jobs.eu.lever.co/e/${JOB_ID}/apply`,
            'lever',
            JOB_ID,
            `https://jobs.eu.lever.co/e/${JOB_ID}/apply`,
        ],
        [
            `https://jobs.ashbyhq.com/E%20x/${JOB_ID}`,
            'ashby',
            JOB_ID,
            `https://jobs.ashbyhq.com/E%20x/${JOB_ID}/application`,
        ],
        ['https://jobs.ashbyhq.com/e', 'ashby', null],
        ['https://greenhouse.io.example.com/e/jobs/12', undefined, null],
    ] as [string, string | undefined, string | null, string?][]) {
        const { service, url } = siteOf({ url: address }, formSites);
        assert.equal(service?.name, name, address);
        assert.equal(service?.jobOf(url) ?? null, job, address);

        if (form !== undefined) {
            assert.equal(service!.formPage(url).href, form);
        }
    }

    const other = siteOf({ url: 'http://www.empresa.example/vaga' }, formSites);
    assert.equal(other.url.href, 'https://www.empresa.example/vaga');
    assert.deepEqual(other.hosts, ['empresa.example']);
});

const field = (question: string, more: Partial<Field> = {}): Field => ({
    question,
    kind: 'text',
    options: [],
    required: false,
    maxLength: null,
    values: [],
    refused: false,
    control: 'text',
    at: [0],
    ...more,
});

await test('names and links are written only when nothing is guessed', () => {
    const answer = (
        asked: Field,
        more: Partial<Facts> = {},
        others = [asked],
    ) => certainAnswer(asked, others, { ...facts, ...more })?.values[0] ?? null;
    const longer = {
        contact: { ...facts.contact, name: 'Ana Maria Exemplo Teste' },
    };

    assert.equal(answer(field('Apelido')), 'Exemplo');
    assert.equal(answer(field('First name'), longer), null);
    assert.equal(answer(field('Full name'), longer), longer.contact.name);
    assert.equal(
        answer(field('Nome'), {}, [field('Nome'), field('Apelido')]),
        null,
    );
    assert.equal(answer(field('Preferred name')), null);
    assert.equal(answer(field('Company name')), null);
    assert.equal(answer(field('GitHub', { maxLength: 5 })), null);
    assert.equal(answer(field('Website')), null);
    assert.equal(
        answer(field('LinkedIn'), {
            links: [
                { label: 'a', url: 'https://linkedin.com/in/a' },
                { label: 'b', url: 'https://linkedin.com/in/b' },
            ],
        }),
        null,
    );
    // The profile knows it, but nobody passed it on to these forms.
    assert.equal(answer(field('Notice period (in days)')), null);

    const code = field('Phone country code', {
        kind: 'choice',
        options: ['Portugal (+351)', 'Espanha (+34)'],
        control: 'select',
    });
    const phone = field('Phone');
    assert.equal(answer(phone, {}, [phone, code]), '210 000 000');
    // A code this program cannot choose stays with the number.
    const list = { ...code, options: ['PT', 'ES'] };
    assert.equal(answer(phone, {}, [phone, list]), '+351 210 000 000');
});

await test('declarations and personal characteristics are recognised', () => {
    for (const asked of [
        field('Do you consent to us keeping your data?'),
        field('Qual é a sua nacionalidade?'),
        field('What is your age?'),
        field('Confirmação', { options: ['Declaro que é verdade'] }),
        field('Disability status'),
    ]) {
        assert.equal(isSensitive(asked), true, asked.question);
    }

    for (const text of ['Languages', 'Current company', 'Email', 'Manager']) {
        assert.equal(isSensitive(field(text)), false, text);
    }
});
