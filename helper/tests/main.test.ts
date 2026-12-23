import assert from 'node:assert/strict';
import test from 'node:test';
import type { TestContext } from 'node:test';
import type { AiProvider, AiStatus } from '../src/ai/provider.ts';
import { InvalidCodeError, linkComputer } from '../src/api.ts';
import type { Link, LinkStore } from '../src/link.ts';
import { link, start } from '../src/main.ts';
import { fakeAi, makeAi } from './fixtures/helpers.ts';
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
    const claude = fakeAi(context, 'claude', 'good');

    assert.equal(
        await start(
            store,
            [claude.ai()],
            new AbortController().signal,
            null,
            timing,
        ),
        1,
    );
    assert.equal(app.requests.length, 1);
    assert.equal(store.link, null);
});

await test('it does not start without a link or without any AI', async (context) => {
    const lines = silence(context);
    const app = await fakeWebApp(context);
    const store = new MemoryStore();
    const never = new AbortController().signal;
    const claude = fakeAi(context, 'claude', 'signed-out');
    const codex = fakeAi(context, 'codex', 'signed-out');
    const none = [makeAi('claude', () => null), makeAi('codex', () => null)];
    const signedOut = [claude.ai(), codex.ai()];

    assert.equal(await start(store, signedOut, never, null), 1);
    store.link = { server: app.address, token: TOKEN };
    assert.equal(await start(store, none, never, null), 1);
    assert.equal(
        await start(store, signedOut, never, () => Promise.resolve(false)),
        1,
    );
    assert.equal(app.requests.length, 0);
    // No link, no AI, and each AI missing or signed out.
    assert.equal(new Set(lines).size, 6);
    assert.doesNotMatch(lines.join('\n'), /(^|\s):[a-z]/);

    for (const { calls } of [claude, codex]) {
        assert.ok(calls().length > 0);
        assert.ok(calls().every(({ args }) => args[1] === 'status'));
    }
});

for (const ready of ['claude', 'codex'] as const) {
    await test(`${ready} alone is enough to start`, async (context) => {
        silence(context);
        const app = await fakeWebApp(context);
        app.answers['next'] = () => ({ status: 401 });
        const store = new MemoryStore();
        store.link = { server: app.address, token: TOKEN };
        const mode = (name: string) => (name === ready ? 'good' : 'signed-out');

        await start(
            store,
            [
                fakeAi(context, 'claude', mode('claude')).ai(),
                fakeAi(context, 'codex', mode('codex')).ai(),
            ],
            new AbortController().signal,
            () => assert.fail('It asked to sign in.'),
        );

        assert.deepEqual(app.requests[0]!.body['ai'], {
            claude: 'signed_out',
            codex: 'signed_out',
            [ready]: 'ready',
        });
    });
}

await test('it can start the sign-in of the program itself', async (context) => {
    silence(context);
    const app = await fakeWebApp(context);
    app.answers['next'] = () => ({ status: 401 });
    const store = new MemoryStore();
    store.link = { server: app.address, token: TOKEN };
    const signedIn: string[] = [];
    const ai = (name: AiProvider['name']): AiProvider => ({
        name,
        status: () =>
            Promise.resolve<AiStatus>(
                signedIn.includes(name) ? 'ready' : 'signed_out',
            ),
        signIn: () => {
            signedIn.push(name);

            return Promise.resolve();
        },
        run: () => Promise.reject(new Error('unused')),
    });
    const questions: string[] = [];

    await start(
        store,
        [ai('claude'), ai('codex')],
        new AbortController().signal,
        (question) => {
            questions.push(question);

            return Promise.resolve(question.includes('Codex'));
        },
    );

    assert.deepEqual(signedIn, ['codex']);
    assert.equal(questions.length, 2);
    assert.equal(app.requests.length, 1);
});
