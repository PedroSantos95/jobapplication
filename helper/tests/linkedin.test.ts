import assert from 'node:assert/strict';
import { existsSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import type { BrowserTask } from '../src/browser/tasks.ts';
import type { Link } from '../src/link.ts';
import { forgetLinkedIn } from '../src/main.ts';
import { setUpBrowser, signingIn, task } from './fixtures/browser.ts';
import { COOKIE, PASSWORD } from './fixtures/fake-linkedin.ts';
import { until } from './fixtures/helpers.ts';
import { TOKEN } from './fixtures/web-app.ts';

await test('the person signs in themselves and nothing secret leaves the browser', async (context) => {
    const { app, browsers, folder, linkedIn, log, pictures, reports, start } =
        await setUpBrowser(context);
    const signedIn = signingIn(browsers);
    const stop = start([task('linkedin_connect')]);
    await signedIn;
    await until(() => app.of('result').length === 1, 'the result');
    assert.deepEqual(app.of('result')[0]!.body, {
        attempt: 1,
        result: { connected: true },
        provider: null,
        model: null,
    });
    assert.deepEqual(app.requests[0]!.body['capabilities'], ['ai', 'browser']);
    await stop();

    // The session is still there after a restart.
    linkedIn.visits.length = 0;
    const again = start([task('linkedin_connect')]);
    await until(() => app.of('result').length === 2, 'the second result');
    assert.deepEqual(app.of('result')[1]!.body['result'], { connected: true });
    assert.ok(!linkedIn.visits.includes('/login'));
    await again();

    const said = JSON.stringify(app.requests) + log.join('\n');
    assert.ok(!said.includes(PASSWORD) && !said.includes(COOKIE));
    assert.deepEqual(pictures(), []);
    assert.deepEqual(readdirSync(folder), ['browser']);

    // The command removes it, and tells the web app.
    const lines: string[] = [];
    context.mock.method(console, 'log', (line: string) => lines.push(line));
    const link: Link = { server: app.address, token: TOKEN };
    const store = {
        read: () => Promise.resolve(link),
        write: () => Promise.resolve(),
        clear: () => Promise.resolve(),
    };
    assert.equal(await forgetLinkedIn(store, browsers, reports), 0);
    assert.equal(existsSync(join(folder, 'browser', 'linkedin')), false);
    assert.deepEqual(app.of('report')[0]!.body, { event: 'session_removed' });
    assert.equal(lines.length, 1);

    start([task('linkedin_connect')], {}, { signInMs: 500 });
    await until(() => app.of('result').length === 3, 'the third result');
    assert.deepEqual(app.of('result')[2]!.body['result'], { connected: false });
});

await test('the button removes the session', async (context) => {
    const { app, browsers, folder, start } = await setUpBrowser(context);
    const signedIn = signingIn(browsers);
    start([task('linkedin_connect'), task('linkedin_disconnect')]);
    await signedIn;
    await until(() => app.of('result').length === 2, 'both results');

    assert.deepEqual(app.of('result')[1]!.body['result'], { removed: true });
    assert.equal(existsSync(join(folder, 'browser', 'linkedin')), false);
});

await test('a sign-in the person does not finish is not a connection', async (context) => {
    const { app, browsers, pictures, start } = await setUpBrowser(context);
    const typed = signingIn(browsers, false);
    start([task('linkedin_connect')], {}, { signInMs: 3_000 });
    await typed;
    await until(() => app.of('result').length === 1, 'the result');

    assert.deepEqual(app.of('result')[0]!.body['result'], { connected: false });
    assert.equal(app.of('report').length, 0);
    assert.deepEqual(pictures(), []);
});

await test('with the switch off it opens nothing on LinkedIn but still opens other sites', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    const other: BrowserTask = {
        profile: 'general',
        hosts: () => ['127.0.0.1'],
        run: async (_, { open }) => {
            const window = await open();
            await window.visit(await window.page(), `${linkedIn.origin}/jobs/`);

            return { text: 'x' };
        },
    };
    start(
        [
            task('linkedin_connect', { linkedin_enabled: false }),
            task('linkedin_disconnect', { linkedin_enabled: undefined }),
            task('site_visit', { linkedin_enabled: false }),
        ],
        { site_visit: { 1: other } },
    );
    await until(() => app.of('result').length === 1, 'the other site');

    assert.deepEqual(
        app.of('stop').map(({ body }) => [body['state'], body['error_code']]),
        [
            ['failed', 'not_allowed'],
            ['failed', 'not_allowed'],
        ],
    );
    assert.deepEqual(
        linkedIn.visits.filter((path) => path !== '/favicon.ico'),
        ['/jobs/'],
    );
});

await test('switching it off closes the window of a running task', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    // Off only once the window is there, however long that takes.
    const isOpen = () => linkedIn.visits.includes('/login');
    app.answers['renew'] = () => ({
        status: 200,
        body: {
            lease_seconds: isOpen() ? 60 : 9,
            linkedin_enabled: !isOpen(),
        },
    });
    start([task('linkedin_connect', { lease_seconds: 9 })]);
    await until(isOpen, 'the window');
    await until(() => app.of('stop').length === 1, 'the stop');

    assert.equal(app.of('stop')[0]!.body['error_code'], 'not_allowed');
});
