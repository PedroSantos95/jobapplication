import assert from 'node:assert/strict';
import test from 'node:test';
import type { TestContext } from 'node:test';
import { setUpBrowser, signingIn, task } from './fixtures/browser.ts';
import type { LinkedInSite } from '../src/linkedin/tasks.ts';
import { slowly } from './fixtures/fake-linkedin.ts';
import { until } from './fixtures/helpers.ts';
import {
    contacts,
    cv,
    follow,
    oneStep,
    type ApplyForm,
    type ApplyPage,
} from './fixtures/linkedin-forms.ts';

const base64 = (text: string) => Buffer.from(text).toString('base64');
const files = {
    cv: { name: 'CV Ana Exemplo.pdf', content: base64('%PDF cv sintético') },
    letter: { name: 'Carta Ana.pdf', content: base64('%PDF carta sintética') },
};

const input = (more: Record<string, unknown> = {}) => ({
    job_id: '101',
    submit: true,
    files,
    contact: {
        name: 'Ana Exemplo',
        email: 'ana@example.com',
        phone: '+351 910 000 000',
        location: 'Lisboa',
    },
    links: [{ label: 'GitHub', url: 'https://example.com/ana' }],
    preferences: {
        salary_amount: null,
        salary_period: null,
        notice_period_days: 30,
        right_to_work_eu: true,
    },
    answers: [],
    saved_answers: [],
    ...more,
});

const apply = (more: Record<string, unknown> = {}) =>
    task('linkedin_apply', { input: input(more) });

const manySteps: ApplyForm = {
    steps: [
        { title: 'Contactos', fields: contacts },
        {
            title: 'Documentos',
            fields: [cv, { label: 'Carta de apresentação', type: 'file' }],
        },
        {
            title: 'Perguntas',
            fields: [
                {
                    label: 'Localização (cidade)',
                    type: 'city',
                    options: ['Lisboa, Lisboa, Portugal', 'Lisboa Velha'],
                    required: true,
                },
                { label: 'GitHub', type: 'text' },
                {
                    label: 'Notice period (in days)',
                    type: 'number',
                    required: true,
                },
                {
                    label: 'Are you legally authorized to work in the European Union?',
                    type: 'radio',
                    options: ['Yes', 'No'],
                    required: true,
                },
                { label: 'Mensagem', type: 'textarea' },
            ],
        },
        { title: 'Rever', fields: [follow] },
    ],
};

/** The person is signed in, and then the helper gets the tasks. */
async function setUp(
    context: TestContext,
    page: ApplyPage,
    site: Partial<LinkedInSite> = {},
) {
    const browser = await setUpBrowser(context);
    const { app, browsers, linkedIn } = browser;
    linkedIn.state.forms = { 101: page };
    app.answers['submission'] = app.answers['renew']!;

    return {
        ...browser,
        run: async (...tasks: ReturnType<typeof apply>[]) => {
            const signedIn = signingIn(browsers);
            browser.start([task('linkedin_connect'), ...tasks], {}, site);
            await signedIn;
            await until(
                () =>
                    app.of('result').length + browser.ends().length >
                    tasks.length,
                'the end',
            );
        },
        part: () =>
            app.of('part').at(-1)?.body['part'] as {
                files: string[];
                fields: {
                    question: string;
                    values: string[];
                    source: string;
                }[];
            },
        result: () =>
            app.of('result')[1]?.body['result'] as
                | { outcome: string; questions: Record<string, unknown>[] }
                | undefined,
        stopped: () => browser.ends()[0]?.body,
    };
}

await test('a form of one step is sent with the approved CV and nothing extra', async (context) => {
    const { app, linkedIn, log, part, result, run } = await setUp(
        context,
        oneStep,
    );
    await run(apply());

    assert.deepEqual(result(), { outcome: 'sent', questions: [] });
    assert.equal(linkedIn.sent.length, 1);
    assert.deepEqual(linkedIn.sent[0], {
        answers: {
            'Endereço de email': ['ana@example.com'],
            'Código do país do telefone': ['Portugal (+351)'],
            'Número de telemóvel': ['910 000 000'],
            [follow.label]: [],
        },
        files: [{ label: 'Currículo', ...files.cv }],
    });
    assert.deepEqual(part().files, ['cv']);
    assert.deepEqual(part().fields.at(-1), {
        question: follow.label,
        kind: 'agreement',
        values: [],
        source: 'blank',
    });

    // The form is kept and the permission given before anything is submitted.
    const order = app.requests
        .map(({ path }) => path.split('/').at(-1))
        .filter((path) => ['part', 'submission', 'result'].includes(path!));
    assert.deepEqual(order.slice(-3), ['part', 'submission', 'result']);
    assert.ok(!/Ana|910|example\.com/.test(log.join('\n')));
});

await test('a form of several steps is filled in from the profile and the preferences', async (context) => {
    const { linkedIn, part, result, run } = await setUp(context, manySteps);
    await run(apply());

    assert.equal(result()?.outcome, 'sent');
    const { answers, files: sent } = linkedIn.sent[0]!;
    assert.deepEqual(answers['Localização (cidade)'], [
        'Lisboa, Lisboa, Portugal',
    ]);
    assert.deepEqual(answers['GitHub'], ['https://example.com/ana']);
    assert.deepEqual(answers['Notice period (in days)'], ['30']);
    assert.deepEqual(
        answers['Are you legally authorized to work in the European Union?'],
        ['Yes'],
    );
    assert.deepEqual(answers['Mensagem'], []);
    assert.deepEqual(
        sent.map(({ name }) => name),
        [files.cv.name, files.letter.name],
    );
    assert.deepEqual(part().files, ['cv', 'letter']);
});

await test('it stops before submitting when the person has to confirm', async (context) => {
    const { app, linkedIn, part, result, run } = await setUp(
        context,
        manySteps,
    );
    await run(apply({ submit: false }));

    assert.deepEqual(result(), { outcome: 'review', questions: [] });
    assert.ok(part().fields.length > 5);
    assert.equal(app.of('submission').length, 0);
    assert.equal(linkedIn.sent.length, 0);
});

const asking: ApplyForm = {
    steps: [
        { title: 'Contactos', fields: [...contacts, cv] },
        {
            title: 'Perguntas',
            fields: [
                {
                    label: 'Qual é a sua expectativa salarial?',
                    type: 'number',
                    required: true,
                },
                {
                    label: 'Precisa de patrocínio para um visto?',
                    type: 'radio',
                    options: ['Sim', 'Não'],
                    required: true,
                    value: 'Não',
                },
                {
                    label: 'Declaro que as informações são verdadeiras',
                    type: 'checkbox',
                    required: true,
                },
                { label: 'Género', type: 'select', options: ['A', 'B'] },
            ],
        },
    ],
};

await test('what is not certain is asked, and nothing is submitted', async (context) => {
    const { app, linkedIn, result, run } = await setUp(context, asking);
    await run(apply());

    assert.equal(result()?.outcome, 'questions');
    assert.deepEqual(
        result()?.questions.map(({ question, kind, options, suggestion }) => [
            question,
            kind,
            options,
            suggestion,
        ]),
        [
            ['Qual é a sua expectativa salarial?', 'number', [], []],
            // What the page suggests is not an answer of the person.
            [
                'Precisa de patrocínio para um visto?',
                'choice',
                ['Sim', 'Não'],
                ['Não'],
            ],
            ['Declaro que as informações são verdadeiras', 'agreement', [], []],
        ],
    );
    assert.equal(app.of('submission').length, 0);
    assert.equal(linkedIn.sent.length, 0);
});

await test('the answers of the person complete the form', async (context) => {
    const { linkedIn, part, result, run } = await setUp(context, asking);
    await run(
        apply({
            answers: [
                {
                    question: 'Precisa de patrocínio para um visto?',
                    kind: 'choice',
                    values: ['Sim'],
                },
                {
                    question: 'Declaro que as informações são verdadeiras',
                    kind: 'agreement',
                    values: ['yes'],
                },
            ],
            saved_answers: [
                {
                    question: 'qual e a sua expectativa salarial',
                    kind: 'number',
                    values: ['42000'],
                },
            ],
        }),
    );

    assert.equal(result()?.outcome, 'sent');
    const { answers } = linkedIn.sent[0]!;
    assert.deepEqual(answers['Precisa de patrocínio para um visto?'], ['Sim']);
    assert.deepEqual(answers['Qual é a sua expectativa salarial?'], ['42000']);
    assert.deepEqual(answers['Género'], []);
    assert.deepEqual(
        part()
            .fields.slice(-4)
            .map(({ source }) => source),
        ['saved', 'answered', 'answered', 'blank'],
    );
});

await test('an answer the page refuses goes back to the person', async (context) => {
    const { linkedIn, result, run } = await setUp(context, {
        steps: [
            {
                title: 'Contactos',
                fields: [
                    ...contacts,
                    cv,
                    {
                        label: 'Código postal',
                        type: 'text',
                        required: true,
                        pattern: '^\\d{4}-\\d{3}$',
                    },
                ],
            },
            { title: 'Rever', fields: [] },
        ],
    });
    await run(
        apply({
            answers: [
                { question: 'Código postal', kind: 'text', values: ['1000'] },
            ],
        }),
    );

    assert.equal(result()?.outcome, 'questions');
    assert.equal(result()?.questions.length, 1);
    assert.equal(result()?.questions[0]!['refused'], true);
    assert.equal(linkedIn.sent.length, 0);
});

for (const [page, outcome] of [
    ['closed', 'job_closed'],
    ['applied', 'already_applied'],
    ['external', 'no_easy_apply'],
    [
        {
            steps: [
                {
                    title: 'Vídeo',
                    fields: [
                        cv,
                        {
                            label: 'Vídeo de apresentação',
                            type: 'file',
                            required: true,
                        },
                    ],
                },
            ],
        },
        'unsupported_form',
    ],
    // Without a place for the CV it would go without the approved one.
    [{ steps: [{ title: 'Contactos', fields: contacts }] }, 'unsupported_form'],
] as const satisfies [ApplyPage, string][]) {
    const name = typeof page === 'string' ? page : page.steps[0].title;
    await test(`"${name}" ends with ${outcome}`, async (context) => {
        const { app, linkedIn, result, run } = await setUp(context, page);
        await run(apply());

        assert.deepEqual(result(), { outcome, questions: [] });
        assert.equal(app.of('submission').length, 0);
        assert.equal(linkedIn.sent.length, 0);
    });
}

await test('nothing is submitted when the web app says no at the last moment', async (context) => {
    const { app, browsers, linkedIn, start } = await setUp(context, oneStep);
    app.answers['submission'] = () => ({ status: 409 });
    const signedIn = signingIn(browsers);
    start([task('linkedin_connect'), apply()]);
    await signedIn;
    await until(() => app.of('submission').length === 1, 'the question');
    const asked = app.of('next').length;
    await until(() => app.of('next').length > asked + 1, 'the next request');

    assert.equal(linkedIn.sent.length, 0);
    assert.equal(app.of('result').length, 1);
});

/** Nothing answers, but the form has to get there first, however slowly. */
const noAnswerMs = 3_000;

// All of them pause LinkedIn, also when nothing says what happened.
for (const [after, event, site] of [
    ['lost', 'unconfirmed', { confirmMs: noAnswerMs }],
    ['blank', 'unconfirmed', { confirmMs: noAnswerMs }],
    ['captcha', 'captcha', {}],
    ['late', 'captcha', { ...slowly, confirmMs: 300 }],
    ['loading', 'captcha', { ...slowly, confirmMs: 300 }],
    ['moving', 'captcha', { ...slowly, lookEveryMs: 1 }],
] as const) {
    await test(`"${after}" after the final click is not known, and not repeated`, async (context) => {
        const { app, linkedIn, result, run, stopped } = await setUp(
            context,
            { ...oneStep, after },
            site,
        );
        await run(apply());

        assert.equal(result(), undefined);
        assert.deepEqual(stopped(), {
            attempt: 1,
            state: 'waiting_for_user',
            error_code: `linkedin_${event}`,
        });
        assert.deepEqual(
            app.of('report').map(({ body }) => body),
            [{ event }],
        );
        assert.equal(linkedIn.sent.length, 1);
        assert.equal(app.of('submission').length, 1);
    });
}

for (const challenge of ['form', 'step'] as const) {
    await test(`a late CAPTCHA instead of the ${challenge} is not taken for a form it does not know`, async (context) => {
        const { app, linkedIn, result, run, stopped } = await setUp(
            context,
            { ...manySteps, challenge },
            { ...slowly, pageMs: 300 },
        );
        await run(apply());

        assert.equal(result(), undefined);
        assert.equal(stopped()?.['error_code'], 'linkedin_captcha');
        assert.deepEqual(app.of('report')[0]!.body, { event: 'captcha' });
        assert.equal(app.of('submission').length, 0);
        assert.equal(linkedIn.sent.length, 0);
    });
}

await test('without a session it stops and says so', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    linkedIn.state.forms = { 101: oneStep };
    start([apply()]);
    await until(() => app.of('stop').length === 1, 'the stop');

    assert.deepEqual(app.of('report')[0]!.body, { event: 'signed_out' });
    assert.equal(linkedIn.sent.length, 0);
});
