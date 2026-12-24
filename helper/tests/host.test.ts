import assert from 'node:assert/strict';
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { hostname, tmpdir, userInfo } from 'node:os';
import { join } from 'node:path';
import { PassThrough } from 'node:stream';
import { createInterface } from 'node:readline';
import test from 'node:test';
import type { TestContext } from 'node:test';
import type { AiName } from '../src/ai/provider.ts';
import type { Task } from '../src/api.ts';
import { Browsers } from '../src/browser/browser.ts';
import { Screenshots } from '../src/browser/screenshots.ts';
import { Events } from '../src/events.ts';
import { Host } from '../src/host.ts';
import type { HostCommand, HostMessage } from '../src/host.ts';
import { LinkedInReports } from '../src/linkedin/reports.ts';
import { removeData } from '../src/main.ts';
import { fakeAi, isRunning, MemoryStore, until } from './fixtures/helpers.ts';
import { fakeWebApp, timing, TOKEN } from './fixtures/web-app.ts';

type Status = Extract<HostMessage, { type: 'status' }>;
type Answer = Extract<HostMessage, { type: 'answer' }>;

const task: Task = {
    id: 'tarefa-1',
    type: 'ai_check',
    version: 1,
    attempt: 1,
    input: { prompt: 'segredo-do-pedido' },
    lease_seconds: 60,
    ai_provider: 'claude',
};

const TRACES = ['browser', 'screenshots', 'linkedin-reports.json'];

/** What work for an account leaves on the computer. */
function leaveTraces(folder: string): void {
    for (const profile of ['linkedin', 'visitor', 'general']) {
        mkdirSync(join(folder, 'browser', profile), { recursive: true });
        writeFileSync(join(folder, 'browser', profile, 'Cookies'), 'x');
    }

    mkdirSync(join(folder, 'screenshots'));
    writeFileSync(join(folder, 'screenshots', 'x.png'), 'x');
    writeFileSync(join(folder, 'linkedin-reports.json'), '["warning"]');
}

async function startHost(
    context: TestContext,
    options: {
        linked?: boolean;
        modes?: Partial<Record<AiName, string>>;
        tasks?: Task[];
    } = {},
) {
    const app = await fakeWebApp(context, options.tasks);
    const folder = mkdtempSync(join(tmpdir(), 'helper-host-'));
    const store = new MemoryStore();
    const messages: HostMessage[] = [];
    const input = new PassThrough();
    const claude = fakeAi(context, 'claude', options.modes?.claude ?? 'good');
    const codex = fakeAi(
        context,
        'codex',
        options.modes?.codex ?? 'signed-out',
    );

    if (options.linked ?? true) {
        store.link = { server: app.address, token: TOKEN };
    }

    const running = new Host({
        store,
        providers: [claude.ai(), codex.ai()],
        browser: {
            // No browser, so nothing opens in these tests.
            browsers: new Browsers(folder, { findProgram: () => null }),
            reports: new LinkedInReports(folder),
            screenshots: new Screenshots(folder),
            tasks: {},
        },
        events: new Events(folder),
        send: (message) => messages.push(message),
        timing,
    }).run(createInterface({ input }));
    context.after(async () => {
        input.end();
        await running;
        rmSync(folder, { recursive: true, force: true });
    });

    const status = () =>
        messages.filter((m): m is Status => m.type === 'status').at(-1);
    const answers = () =>
        messages.filter((m): m is Answer => m.type === 'answer');

    return {
        app,
        claude,
        codex,
        folder,
        input,
        messages,
        running,
        status,
        store,
        is: (state: Status['state']) =>
            until(() => status()?.state === state, `the state ${state}`),
        send: (command: HostCommand) =>
            input.write(`${JSON.stringify(command)}\n`),
        async ask(command: HostCommand): Promise<Answer> {
            const before = answers().length;
            this.send(command);
            await until(() => answers().length > before, 'the answer');

            return answers().at(-1)!;
        },
    };
}

await test('the first start asks for the account, and a code links it', async (context) => {
    const host = await startHost(context, { linked: false });
    await host.is('attention');
    assert.equal(host.status()!.linked, false);

    const link = {
        command: 'link',
        server: host.app.address,
        code: 'ABCD-EFGH',
    } as const;
    const insecure = await host.ask({ ...link, server: 'http://example.test' });
    assert.equal(insecure.ok, false);
    assert.match(insecure.text, /https/);

    host.app.answers['link'] = () => ({ status: 422 });
    assert.equal((await host.ask(link)).ok, false);
    assert.equal(host.store.link, null);

    host.app.answers['link'] = () => ({ status: 201, body: { token: TOKEN } });
    assert.equal((await host.ask(link)).ok, true);
    await host.is('connected');
    assert.equal(host.status()!.linked, true);
    assert.equal(host.status()!.server, host.app.address);

    // A second code would leave the first link without an owner.
    assert.equal((await host.ask(link)).ok, false);
    assert.doesNotMatch(JSON.stringify(host.messages), new RegExp(TOKEN));
});

await test('without any AI it says what is missing, and notices the sign-in', async (context) => {
    const host = await startHost(context, {
        modes: { claude: 'signed-out', codex: 'signed-out' },
    });
    await host.is('attention');
    assert.deepEqual(
        host.status()!.ais.map(({ name, status }) => [name, status]),
        [
            ['claude', 'signed_out'],
            ['codex', 'signed_out'],
        ],
    );
    assert.doesNotMatch(JSON.stringify(host.messages), /(^|\s):[a-z]/);

    host.codex.mode('good');
    host.send({ command: 'check' });
    await host.is('connected');
});

await test('a pause lets the task finish and takes no other', async (context) => {
    const tasks: Task[] = [];
    const host = await startHost(context, { modes: { claude: 'hang' }, tasks });
    await host.is('connected');
    tasks.push(task);
    await host.is('working');
    await until(() => host.claude.runs().length === 1, 'Claude to start');

    host.send({ command: 'pause' });
    await until(() => host.status()!.paused, 'the pause');
    assert.equal(host.status()!.state, 'working');
    assert.equal(isRunning(host.claude.runs()[0]!.pid), true);

    host.app.answers['renew'] = () => ({ status: 409 });
    const paused = await startHost(context);
    await paused.is('connected');
    paused.send({ command: 'pause' });
    await paused.is('paused');
    const before = paused.app.of('next').length;
    await until(
        () => paused.app.of('next').length > before + 1,
        'the helper to stay in touch',
    );
    const { body } = paused.app.of('next').at(-1)!;
    assert.deepEqual(body['capabilities'], []);
    assert.equal(body['paused'], true);

    paused.send({ command: 'resume' });
    await paused.is('connected');
    await until(
        () => !('paused' in paused.app.of('next').at(-1)!.body),
        'the work to go on',
    );
});

await test('it says when it is offline and when it is back', async (context) => {
    const host = await startHost(context);
    await host.is('connected');
    const { next } = host.app.answers;
    host.app.answers['next'] = () => ({ status: 503 });
    await host.is('offline');
    host.app.answers['next'] = next!;
    await host.is('connected');
});

await test('it says when there is a newer version, and works on', async (context) => {
    const host = await startHost(context);
    host.app.answers['next'] = () => ({
        status: 200,
        body: { task: null, latest_version: '9.8.7' },
    });
    await until(() => host.status()?.update != null, 'the notice');
    assert.match(host.status()!.update!, /9\.8\.7/);
    assert.equal(host.status()!.state, 'connected');

    // Only a version is shown, whatever the web app sends.
    host.app.answers['next'] = () => ({
        status: 200,
        body: { task: null, latest_version: 'visite http://example.test' },
    });
    await until(() => host.status()!.update === null, 'no notice');
});

await test('a version that is too old asks for the update until it is there', async (context) => {
    const host = await startHost(context);
    host.app.answers['next'] = () => ({
        status: 426,
        body: { error_code: 'helper_outdated', latest_version: '9.8.7' },
    });
    await host.is('attention');
    assert.match(host.status()!.text, /Instale a nova/);
    assert.match(host.status()!.update!, /9\.8\.7/);

    host.app.answers['next'] = () => ({ status: 200, body: { task: null } });
    await host.is('connected');
});

await test('a removed computer forgets the link and can be linked again', async (context) => {
    const host = await startHost(context);
    leaveTraces(host.folder);
    host.app.answers['next'] = () => ({ status: 401 });
    await until(() => host.status()?.linked === false, 'the refusal');
    assert.equal(host.status()!.state, 'attention');
    assert.equal(host.store.link, null);
    assert.match(host.status()!.text, /Apaguei/);

    for (const name of TRACES) {
        assert.equal(existsSync(join(host.folder, name)), false, name);
    }

    host.app.answers['next'] = () => ({ status: 200, body: { task: null } });
    const answer = await host.ask({
        command: 'link',
        server: host.app.address,
        code: 'ABCD-EFGH',
    });
    assert.equal(answer.ok, true);
    await host.is('connected');
});

await test('a session that could not be deleted is never left for another account', async (context) => {
    const forgetAll = context.mock.method(Browsers.prototype, 'forgetAll', () =>
        Promise.reject(new Error('in use')),
    );
    const host = await startHost(context);
    leaveTraces(host.folder);
    host.app.answers['next'] = () => ({ status: 401 });
    await until(() => host.status()?.linked === false, 'the refusal');
    assert.match(host.status()!.text, /não consegui apagar/);
    // Without it, the next start would not know that something is left.
    assert.equal(host.store.link?.token, TOKEN);

    host.app.answers['next'] = () => ({ status: 200, body: { task: null } });
    host.app.answers['link'] = () => ({
        status: 201,
        body: { token: 'token-novo' },
    });
    const link = {
        command: 'link',
        server: host.app.address,
        code: 'ABCD-EFGH',
    } as const;
    assert.equal((await host.ask(link)).ok, false);
    assert.equal(host.app.of('link').length, 0);

    forgetAll.mock.restore();
    assert.equal((await host.ask(link)).ok, true);
    assert.equal(host.store.link?.token, 'token-novo');
    assert.equal(existsSync(join(host.folder, 'browser')), false);
    await host.is('connected');
});

await test('quitting, or losing the program with the icon, gives the task back', async (context) => {
    for (const quit of ['stop', 'end'] as const) {
        const host = await startHost(context, {
            modes: { claude: 'hang' },
            tasks: [task],
        });
        await until(() => host.claude.runs().length === 1, 'Claude to start');

        if (quit === 'stop') {
            host.send({ command: 'stop' });
        } else {
            host.input.end();
        }

        await host.running;
        assert.equal(isRunning(host.claude.runs()[0]!.pid), false);
        assert.equal(
            host.app.of('stop')[0]!.body['error_code'],
            'helper_stopped',
        );
    }
});

await test('the LinkedIn session is removed between tasks, never during one', async (context) => {
    const tasks: Task[] = [];
    const host = await startHost(context, { modes: { claude: 'hang' }, tasks });
    const profile = join(host.folder, 'browser', 'linkedin');
    mkdirSync(profile, { recursive: true });
    await host.is('connected');

    assert.equal((await host.ask({ command: 'forget-linkedin' })).ok, true);
    assert.equal(existsSync(profile), false);

    mkdirSync(profile, { recursive: true });
    tasks.push(task);
    await host.is('working');
    assert.equal((await host.ask({ command: 'forget-linkedin' })).ok, false);
    assert.equal(existsSync(profile), true);
});

await test('the diagnostics have no personal data, token or prompt', async (context) => {
    const host = await startHost(context, {
        modes: { claude: 'busy' },
        tasks: [task],
    });
    await until(() => host.app.of('stop').length === 1, 'the stop');
    const file = join(host.folder, 'diagnostics.json');

    assert.equal((await host.ask({ command: 'diagnostics', file })).ok, true);
    const text = readFileSync(file, 'utf8');
    const { ai, events, linked } = JSON.parse(text) as {
        ai: object;
        events: string[];
        linked: boolean;
    };
    assert.equal(linked, true);
    assert.deepEqual(ai, { claude: 'ready', codex: 'signed_out' });
    assert.ok(events.some((line) => line.includes('tarefa-1')));

    for (const secret of [
        TOKEN,
        'segredo',
        host.app.address,
        hostname(),
        userInfo().username,
        tmpdir(),
    ]) {
        assert.equal(text.includes(secret), false, secret);
    }

    // The folder does not exist, so this one cannot be written.
    const nowhere = join(host.folder, 'nada', 'x.json');
    assert.equal(
        (await host.ask({ command: 'diagnostics', file: nowhere })).ok,
        false,
    );
});

await test('uninstalling deletes the token and every file', async (context) => {
    context.mock.method(console, 'log', () => undefined);
    const folder = mkdtempSync(join(tmpdir(), 'helper-data-'));
    mkdirSync(join(folder, 'browser', 'linkedin'), { recursive: true });
    writeFileSync(join(folder, 'browser', 'linkedin', 'Cookies'), 'x');
    const store = new MemoryStore();
    store.link = { server: 'https://example.test', token: TOKEN };

    assert.equal(await removeData(store, folder), 0);
    assert.equal(store.link, null);
    assert.equal(existsSync(folder), false);
    // Again, when there is nothing left.
    assert.equal(await removeData(store, folder), 0);
});
