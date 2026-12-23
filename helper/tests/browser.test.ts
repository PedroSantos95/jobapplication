import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import {
    mkdirSync,
    readdirSync,
    readFileSync,
    utimesSync,
    writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import { isAllowedAddress } from '../src/browser/browser.ts';
import { Screenshots } from '../src/browser/screenshots.ts';
import type { BrowserTask } from '../src/browser/tasks.ts';
import { setUpBrowser, task, visiting } from './fixtures/browser.ts';
import { until } from './fixtures/helpers.ts';

await test('a window opens only the addresses of its task', () => {
    const hosts = ['linkedin.com'];
    const allowed = ['https://linkedin.com/', 'https://www.linkedin.com/feed/'];
    const refused = [
        'http://www.linkedin.com/',
        'https://linkedin.com.example.test/',
        'https://notlinkedin.com/',
        'https://example.test/?linkedin.com',
        'https://linkedin.com@example.test/',
        'file:///C:/Windows/win.ini',
        'javascript:alert(1)',
        'edge://settings',
        '',
    ];

    for (const address of allowed) {
        assert.equal(isAllowedAddress(address, hosts), true, address);
    }

    for (const address of refused) {
        assert.equal(isAllowedAddress(address, hosts), false, address);
    }
});

await test('no tab leaves the hosts of the task', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    const elsewhere = linkedIn.origin.replace('127.0.0.1', 'localhost');
    const addresses: string[] = [];
    const leaving =
        (path: string): BrowserTask['run'] =>
        async (_, { open }) => {
            const window = await open();
            const page = await window.page();
            await window.visit(page, `${linkedIn.origin}/jobs/`);
            await page.evaluate(`location.href = ${JSON.stringify(path)}`);
            await page.waitForTimeout(500);
            addresses.push(page.url());
            await window.visit(page, path);

            return {};
        };
    const shared = { profile: 'general', hosts: () => ['127.0.0.1'] } as const;
    start([task('link'), task('redirect')], {
        link: { 1: { ...shared, run: leaving(`${elsewhere}/jobs/`) } },
        redirect: { 1: { ...shared, run: leaving(`${linkedIn.origin}/away`) } },
    });
    await until(() => app.of('stop').length === 1, 'the first stop');
    assert.equal(app.of('stop')[0]!.body['error_code'], 'address_not_allowed');
    await until(() => app.of('stop').length === 2, 'the second stop');

    assert.equal(
        addresses.some((url) => url.startsWith(elsewhere)),
        false,
    );
});

await test('it asks before submitting, and does not submit without a yes', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    let submitted = 0;
    const submitting = visiting(
        `${linkedIn.origin}/jobs/`,
        { profile: 'general' },
        async ({ beforeSubmitting }) => {
            await beforeSubmitting();
            submitted++;
        },
    );
    app.answers['submission'] = () => ({ status: 409 });
    const stop = start([task('linkedin_send')], { linkedin_send: submitting });
    await until(() => app.of('submission').length === 1, 'the question');
    await stop();
    assert.equal(submitted, 0);

    app.answers['submission'] = app.answers['renew']!;
    start([task('linkedin_send')], { linkedin_send: submitting });
    await until(() => app.of('result').length === 1, 'the result');
    assert.equal(submitted, 1);
});

await test('closing the window stops the task', async (context) => {
    const { app, linkedIn, start } = await setUpBrowser(context);
    start([task('closed')], {
        closed: {
            1: {
                profile: 'general',
                hosts: () => ['127.0.0.1'],
                run: async (_, { open }) => {
                    const window = await open();
                    const page = await window.page();
                    await window.visit(page, `${linkedIn.origin}/jobs/`);
                    await page.close();
                    await page.title();

                    return {};
                },
            },
        },
    });
    await until(() => app.of('stop').length === 1, 'the stop');

    assert.deepEqual(app.of('stop')[0]!.body, {
        attempt: 1,
        state: 'waiting_for_user',
        error_code: 'browser_closed',
    });
});

await test('without a browser it offers no browser work', async (context) => {
    const { app, browsers, start } = await setUpBrowser(context);
    browsers.isInstalled = () => false;
    start([]);
    await until(() => app.of('next').length === 1, 'a request');

    assert.deepEqual(app.requests[0]!.body['capabilities'], ['ai']);
});

await test('pictures are deleted after three days', async (context) => {
    const { folder } = await setUpBrowser(context);
    const screenshots = new Screenshots(folder);
    await screenshots.deleteOld();
    mkdirSync(join(folder, 'screenshots'));
    const day = 24 * 60 * 60;

    for (const [name, days] of [
        ['old.png', 3.1],
        ['new.png', 2.9],
    ] as const) {
        const path = join(folder, 'screenshots', name);
        const time = Date.now() / 1000 - days * day;
        writeFileSync(path, 'x');
        utimesSync(path, time, time);
    }

    await screenshots.deleteOld();
    assert.deepEqual(readdirSync(join(folder, 'screenshots')), ['new.png']);
});

await test(
    'only the current Windows user can open the folder',
    { skip: process.platform !== 'win32' },
    async (context) => {
        const { browsers, folder } = await setUpBrowser(context);
        const window = await browsers.open(
            'general',
            ['127.0.0.1'],
            new AbortController().signal,
        );
        await window.close();
        const profile = join(folder, 'browser', 'general');
        const file = join(profile, 'Local State');
        assert.ok(readFileSync(file).length > 0);

        for (const path of [folder, profile, file]) {
            const access = execFileSync('icacls.exe', [path], {
                encoding: 'latin1',
            }).replace(path, '');
            assert.doesNotMatch(
                access,
                /SYSTEM|S-1-5-18|Administra|S-1-5-32|Users|Everyone|S-1-1-0/i,
                path,
            );
        }
    },
);
