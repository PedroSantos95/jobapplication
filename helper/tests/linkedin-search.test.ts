import assert from 'node:assert/strict';
import test from 'node:test';
import type { TestContext } from 'node:test';
import { setUpBrowser, signingIn, task } from './fixtures/browser.ts';
import { COOKIE, slowly } from './fixtures/fake-linkedin.ts';
import { until } from './fixtures/helpers.ts';
import { recruiter, titleOf } from './fixtures/linkedin-pages.ts';

const search = (more: Record<string, unknown> = {}) =>
    task('linkedin_search', {
        input: {
            keywords: 'automation tools',
            location: null,
            remote: false,
            posted_within: null,
            max_pages: 3,
            max_jobs: 25,
            ...more,
        },
    });

async function setUp(context: TestContext) {
    const browser = await setUpBrowser(context);
    const { app, linkedIn } = browser;

    return {
        ...browser,
        parts: () =>
            app
                .of('part')
                .map(({ body }) => body['part'] as Record<string, unknown>),
        opened: () =>
            linkedIn.visits.filter((path) => path.startsWith('/jobs/view/')),
        ended: () =>
            until(
                () => app.of('result').length + browser.ends().length > 0,
                'the end',
            ),
        stopped: () => browser.ends()[0]?.body,
    };
}

// A busy computer does both: the browser does not open within its limit, or
// the one before still holds its files.
for (const step of ['open', 'forget'] as const) {
    await test(`a run whose browser fails to ${step} goes back to the queue and then works`, async (context) => {
        const { app, browsers, ended, linkedIn, start } = await setUp(context);
        linkedIn.state.results = [['101']];
        const original = browsers[step];
        browsers[step] = (() => {
            browsers[step] = original as never;

            return Promise.reject(new Error('busy'));
        }) as never;
        start([search()]);
        await ended();

        assert.deepEqual(
            app.of('stop').map(({ body }) => body),
            [{ attempt: 1, state: 'queued', error_code: 'browser_error' }],
        );
        assert.deepEqual(app.of('result')[0]!.body['result'], { more: false });
    });
}

await test('each job is sent with only what describes it', async (context) => {
    const { app, ended, linkedIn, log, parts, start } = await setUp(context);
    linkedIn.state.results = [['101', '102'], ['103']];
    linkedIn.state.jobs = { 102: 'plain' };
    start([
        search({ location: 'Lisboa', remote: true, posted_within: 'week' }),
    ]);
    await ended();

    assert.deepEqual(linkedIn.searches[0], {
        keywords: 'automation tools',
        location: 'Lisboa',
        f_WT: '2',
        f_TPR: 'r604800',
    });
    assert.deepEqual(
        linkedIn.searches.map(({ start }) => start),
        [undefined, '2', '3'],
    );
    assert.deepEqual(app.of('result')[0]!.body['result'], { more: false });

    const [structured, plain, last] = parts();
    assert.deepEqual(structured, {
        id: '101',
        easy_apply: true,
        job: {
            title: titleOf('101'),
            hiringOrganization: 'Exemplo Lda',
            jobLocation: [
                {
                    address: {
                        addressLocality: 'Lisboa',
                        addressRegion: null,
                        addressCountry: 'PT',
                    },
                },
            ],
            jobLocationType: null,
            employmentType: ['FULL_TIME'],
            description:
                '&lt;p&gt;Procuramos alguém para a equipa 101.&lt;/p&gt;&lt;ul&gt;&lt;li&gt;PHP&lt;/li&gt;&lt;li&gt;Vue&lt;/li&gt;&lt;/ul&gt;',
            datePosted: '2027-01-12T09:30:00.000Z',
            validThrough: '2027-02-12T09:30:00.000Z',
        },
    });
    // Without structured data, from the elements and the list of results.
    assert.deepEqual(plain, {
        id: '102',
        easy_apply: false,
        job: {
            title: titleOf('102'),
            hiringOrganization: 'Exemplo Lda',
            jobLocation: ['Lisboa, Portugal'],
            jobLocationType: null,
            employmentType: [],
            description:
                '<p>Procuramos alguém para a equipa 102.</p><ul><li>PHP</li><li>Vue</li></ul>',
            datePosted: '2027-01-10',
            validThrough: null,
        },
    });
    assert.equal(last!['id'], '103');

    const said = JSON.stringify(app.requests) + log.join('\n');
    assert.ok(!said.includes(recruiter) && !said.includes('/in/'));
    assert.ok(!log.join('\n').includes('automation'));
});

await test('the window has no session, even when the person is signed in', async (context) => {
    const { app, browsers, linkedIn, start } = await setUp(context);
    linkedIn.state.results = [['101']];
    const signedIn = signingIn(browsers);
    start([
        task('linkedin_connect'),
        search(),
        search(),
        task('linkedin_connect'),
    ]);
    await signedIn;
    await until(() => app.of('result').length === 4, 'all results');

    assert.ok(!linkedIn.jobCookies.join().includes(COOKIE));
    // Each run starts from nothing, so the first page of both has no cookie.
    assert.equal(linkedIn.jobCookies.filter((cookie) => !cookie).length, 2);
    assert.deepEqual(app.of('result')[3]!.body['result'], { connected: true });
});

await test('a run stops at its maximum of jobs and of pages', async (context) => {
    const { app, linkedIn, opened, start } = await setUp(context);
    linkedIn.state.results = [['101', '102'], ['103', '104'], ['105']];
    start([search({ max_jobs: 3 }), search({ max_pages: 1 })]);
    await until(() => app.of('result').length === 2, 'both results');

    assert.deepEqual(
        opened(),
        [101, 102, 103, 101, 102].map((id) => `/jobs/view/${id}`),
    );
    assert.equal(linkedIn.searches.length, 3);
    assert.deepEqual(
        app.of('result').map(({ body }) => body['result']),
        [{ more: true }, { more: true }],
    );
});

await test('no results is not a problem, and suggestions are ignored', async (context) => {
    const { app, ended, opened, parts, start } = await setUp(context);
    start([search()]);
    await ended();

    assert.deepEqual(app.of('result')[0]!.body['result'], { more: false });
    assert.deepEqual([...parts(), ...opened()], []);
});

await test('jobs that are gone are skipped', async (context) => {
    const { app, ended, linkedIn, parts, start } = await setUp(context);
    linkedIn.state.results = [['101', '102', '103', '104']];
    linkedIn.state.jobs = { 101: 'gone', 102: 'elsewhere', 103: 'changed' };
    start([search()]);
    await ended();

    assert.equal(app.of('result').length, 1);
    assert.deepEqual(
        parts().map(({ id, job }) => [id, job !== null]),
        [
            ['101', false],
            ['102', false],
            ['103', false],
            ['104', true],
        ],
    );
});

await test('a changed list of results fails and saves nothing', async (context) => {
    const { app, ended, linkedIn, parts, pictures, start, stopped } =
        await setUp(context);
    linkedIn.state.results = 'changed';
    start([search()]);
    await ended();

    assert.deepEqual(stopped(), {
        attempt: 1,
        state: 'failed',
        error_code: 'page_not_recognized',
    });
    assert.deepEqual(parts(), []);
    assert.equal(app.of('report').length, 0);
    assert.equal(pictures().length, 1);
});

await test('changed job pages fail, and soon', async (context) => {
    const { app, ended, linkedIn, opened, parts, start, stopped } =
        await setUp(context);
    const ids = ['101', '102', '103', '104', '105'];
    linkedIn.state.results = [ids];
    linkedIn.state.jobs = Object.fromEntries(
        ids.map((id) => [id, 'changed' as const]),
    );
    const stop = start([search()]);
    await ended();
    await stop();

    assert.equal(stopped()!['error_code'], 'page_not_recognized');
    assert.equal(opened().length, 3);
    assert.ok(parts().every(({ job }) => job === null));

    // Also when there are fewer jobs than that.
    linkedIn.state.results = [['101']];
    start([search()]);
    await until(() => app.of('stop').length === 2, 'the second stop');
    assert.equal(app.of('stop')[1]!.body['error_code'], 'page_not_recognized');
});

await test('a CAPTCHA halfway pauses LinkedIn and keeps what was found', async (context) => {
    const { app, ended, linkedIn, opened, parts, start, stopped } =
        await setUp(context);
    linkedIn.state.results = [['101', '102', '103']];
    linkedIn.state.jobs = { 102: 'captcha' };
    start([search()]);
    await ended();

    assert.deepEqual(app.of('report')[0]!.body, { event: 'captcha' });
    assert.equal(stopped()!['error_code'], 'linkedin_captcha');
    assert.deepEqual(
        parts().map(({ id }) => id),
        ['101'],
    );
    assert.equal(opened().length, 2);
});

await test('a CAPTCHA that appears late is not taken for a changed page', async (context) => {
    const { app, ended, linkedIn, opened, parts, start, stopped } =
        await setUp(context);
    linkedIn.state.results = 'late';
    const stop = start([search()], {}, slowly);
    await ended();
    await stop();

    assert.equal(stopped()!['error_code'], 'linkedin_captcha');

    // In the page of a job it also stops the rest.
    linkedIn.state.results = [['101', '102']];
    linkedIn.state.jobs = { 101: 'late' };
    start([search()], {}, slowly);
    await until(() => app.of('stop').length === 2, 'the second stop');

    assert.equal(app.of('stop')[1]!.body['error_code'], 'linkedin_captcha');
    assert.deepEqual(
        app.of('report').map(({ body }) => body['event']),
        ['captcha', 'captcha'],
    );
    assert.equal(opened().length, 1);
    assert.deepEqual(parts(), []);
});

for (const status of [409, 422]) {
    await test(`after a ${status} it opens nothing else`, async (context) => {
        const { app, linkedIn, log, opened, start } = await setUp(context);
        linkedIn.state.results = [['101', '102', '103']];
        app.answers['part'] = () => ({ status });
        start([search()]);
        await until(() => app.of('next').length > 2, 'the next request');

        assert.equal(opened().length, 1);
        assert.equal(app.of('result').length + app.of('stop').length, 0);
        assert.match(log.join('\n'), /já não é deste computador/);
    });
}

await test('a part is sent again while there is no answer', async (context) => {
    const { app, ended, linkedIn, parts, start } = await setUp(context);
    linkedIn.state.results = [['101']];
    let failures = 2;
    app.answers['part'] = () =>
        failures-- > 0 ? { status: 503 } : { status: 200, body: {} };
    start([search()]);
    await ended();

    assert.equal(app.of('result').length, 1);
    assert.equal(parts().length, 3);
});
