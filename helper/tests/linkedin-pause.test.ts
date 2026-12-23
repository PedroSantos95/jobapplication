import assert from 'node:assert/strict';
import { existsSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import { HelperApi } from '../src/api.ts';
import { setUpBrowser, task, visiting } from './fixtures/browser.ts';
import { until } from './fixtures/helpers.ts';
import { TOKEN } from './fixtures/web-app.ts';

for (const [path, event, pictured] of [
    ['/captcha', 'captcha', true],
    ['/checkpoint/challenge/1', 'security_check', true],
    ['/restricted', 'warning', true],
    ['/aviso', 'warning', true],
    ['/login', 'signed_out', false],
] as const) {
    await test(`"${path}" pauses LinkedIn with ${event}`, async (context) => {
        const { app, linkedIn, log, pictures, start } =
            await setUpBrowser(context);
        linkedIn.state.show = path;
        start([task('linkedin_visit')], {
            linkedin_visit: visiting(linkedIn.site.home),
        });
        await until(() => app.of('stop').length === 1, 'the stop');

        assert.deepEqual(app.of('report')[0]!.body, { event });
        assert.deepEqual(app.of('stop')[0]!.body, {
            attempt: 1,
            state: 'waiting_for_user',
            error_code: `linkedin_${event}`,
        });
        // The web app knows before the task is given up.
        const paths = app.requests.map((request) => request.path);
        assert.ok(
            paths.indexOf('/api/helper/v1/linkedin/report') <
                paths.findIndex((name) => name.endsWith('/stop')),
        );
        assert.equal(app.of('result').length, 0);
        assert.equal(pictures().length, pictured ? 1 : 0);
        assert.ok(!log.join('\n').includes(linkedIn.origin));
    });
}

await test('a refusal and a sign-in page without a session also pause it', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    const jobs = `${linkedIn.origin}/jobs/`;
    linkedIn.state.status = 429;
    const stop = start([task('linkedin_refused')], {
        linkedin_refused: visiting(jobs),
    });
    await until(() => app.of('stop').length === 1, 'the first stop');
    await stop();
    linkedIn.state.status = 200;
    start([task('linkedin_public'), task('linkedin_jobs')], {
        linkedin_public: visiting(`${linkedIn.origin}/authwall`, {
            profile: 'general',
        }),
        linkedin_jobs: visiting(jobs, { profile: 'general' }),
    });
    await until(() => app.of('result').length === 1, 'an ordinary page');

    assert.deepEqual(
        app.of('report').map(({ body }) => body['event']),
        ['warning', 'sign_in_page'],
    );
});

await test('a check the person leaves unanswered pauses LinkedIn', async (context) => {
    const { app, linkedIn, pictures, start } = await setUpBrowser(context);
    linkedIn.state.show = '/checkpoint/challenge/1';
    start([task('linkedin_connect')], {}, { signInMs: 500 });
    await until(() => app.of('stop').length === 1, 'the stop');

    assert.equal(
        app.of('stop')[0]!.body['error_code'],
        'linkedin_security_check',
    );
    assert.deepEqual(pictures(), []);
});

await test('a pause that does not get through holds LinkedIn back, also after a restart', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    linkedIn.state.show = '/captcha';
    app.answers['report'] = () => ({ status: 503 });
    const other = { ...visiting('')[1]!, linkedIn: false };
    const tasks = {
        linkedin_visit: visiting(linkedIn.site.home),
        site_visit: { 1: other },
    };
    const stop = start([task('linkedin_visit')], tasks);
    await until(() => app.of('stop').length === 1, 'the stop');
    await stop();

    const asked = () => app.of('next').at(-1)!.body['versions'] as object;
    const before = app.of('next').length;
    start([], tasks);
    await until(() => app.of('next').length > before, 'a request');
    assert.ok('site_visit' in asked());
    assert.ok(!('linkedin_visit' in asked()));

    app.answers['report'] = () => ({ status: 200, body: { paused: true } });
    await until(() => 'linkedin_visit' in asked(), 'LinkedIn back');
});

await test('a damaged note counts as a warning', async (context) => {
    const { app, folder, reports } = await setUpBrowser(context);
    writeFileSync(join(folder, 'linkedin-reports.json'), '["capt');
    const api = new HelperApi({ server: app.address, token: TOKEN }, '0.1.0');

    assert.equal(await reports.deliver(api), true);
    assert.deepEqual(app.of('report')[0]!.body, { event: 'warning' });
    assert.equal(existsSync(join(folder, 'linkedin-reports.json')), false);
});
