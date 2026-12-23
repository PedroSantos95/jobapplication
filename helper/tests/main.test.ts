import assert from 'node:assert/strict';
import test from 'node:test';
import type { TestContext } from 'node:test';
import { ClaudeCode } from '../src/ai/claude.ts';
import { InvalidCodeError, linkComputer } from '../src/api.ts';
import type { Link, LinkStore } from '../src/link.ts';
import { link, start } from '../src/main.ts';
import { fakeClaude } from './fixtures/helpers.ts';
import { fakeWebApp, timing, TOKEN } from './fixtures/web-app.ts';

class MemoryStore implements LinkStore {
    link: Link | null = null;

    read(): Promise<Link | null> {
        return Promise.resolve(this.link);
    }

    write(link: Link): Promise<void> {
        this.link = link;

        return Promise.resolve();
    }

    clear(): Promise<void> {
        this.link = null;

        return Promise.resolve();
    }
}

function silence(context: TestContext): string[] {
    const lines: string[] = [];

    for (const name of ['log', 'error'] as const) {
        context.mock.method(console, name, (line: string) => lines.push(line));
    }

    return lines;
}

await test('a code links this computer', async (context) => {
    const lines = silence(context);
    const app = await fakeWebApp(context);
    const store = new MemoryStore();

    assert.equal(
        await link(store, app.address, () => Promise.resolve('ABCD-EFGH\n')),
        0,
    );
    assert.deepEqual(store.link, { server: app.address, token: TOKEN });
    assert.equal(app.requests[0]!.body['code'], 'ABCD-EFGH');
    assert.equal(app.requests[0]!.body['version'], '0.1.0');
    assert.doesNotMatch(lines.join('\n'), new RegExp(TOKEN));
});

await test('a wrong code or address links nothing', async (context) => {
    const lines = silence(context);
    const app = await fakeWebApp(context);
    const store = new MemoryStore();
    const code = () => Promise.resolve('x');
    app.answers['link'] = () => ({ status: 422 });

    assert.equal(await link(store, app.address, code), 1);
    assert.equal(await link(store, 'http://example.test', code), 1);
    assert.equal(await link(store, undefined, code), 1);
    assert.equal(store.link, null);
    assert.equal(new Set(lines).size, 3);
    await assert.rejects(
        linkComputer(app.address, { code: 'x', name: 'x', version: '0.1.0' }),
        InvalidCodeError,
    );
});

await test('a removed helper stops at its next request and forgets the link', async (context) => {
    silence(context);
    const app = await fakeWebApp(context);
    const store = new MemoryStore();
    store.link = { server: app.address, token: TOKEN };
    app.answers['next'] = () => ({ status: 401 });
    const claude = fakeClaude(context, 'good');

    assert.equal(
        await start(
            store,
            new ClaudeCode(() => claude.command),
            new AbortController().signal,
            null,
            timing,
        ),
        1,
    );
    assert.equal(app.requests.length, 1);
    assert.equal(store.link, null);
});

await test('it does not start without a link or without Claude', async (context) => {
    const lines = silence(context);
    const app = await fakeWebApp(context);
    const store = new MemoryStore();
    const never = new AbortController().signal;
    const claude = fakeClaude(context, 'signed-out');
    const ai = new ClaudeCode(() => claude.command);

    assert.equal(await start(store, ai, never, null), 1);
    store.link = { server: app.address, token: TOKEN };
    assert.equal(
        await start(store, new ClaudeCode(() => null), never, null),
        1,
    );
    assert.equal(
        await start(store, ai, never, () => Promise.resolve(false)),
        1,
    );
    assert.equal(app.requests.length, 0);
    assert.equal(new Set(lines).size, 4);
    assert.ok(claude.calls().every(({ args }) => args[1] === 'status'));
});

await test('it can start the sign-in of Claude Code itself', async (context) => {
    silence(context);
    const app = await fakeWebApp(context);
    app.answers['next'] = () => ({ status: 401 });
    const store = new MemoryStore();
    store.link = { server: app.address, token: TOKEN };
    let signedIn = false;

    await start(
        store,
        {
            status: () => Promise.resolve(signedIn ? 'ready' : 'signed_out'),
            signIn: () => {
                signedIn = true;

                return Promise.resolve();
            },
            run: () => Promise.reject(new Error('unused')),
        },
        new AbortController().signal,
        () => Promise.resolve(true),
    );

    assert.equal(signedIn, true);
    assert.equal(app.requests.length, 1);
});
