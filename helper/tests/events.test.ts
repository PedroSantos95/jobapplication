import assert from 'node:assert/strict';
import {
    mkdtempSync,
    readdirSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import messages from '../lang/pt_PT.json' with { type: 'json' };
import { describeError, Events } from '../src/events.ts';
import { takeLock } from '../src/lock.ts';

await test('events are kept in order, and only the last ones', async (context) => {
    const folder = mkdtempSync(join(tmpdir(), 'helper-events-'));
    context.after(() => rmSync(folder, { recursive: true, force: true }));
    writeFileSync(
        join(folder, 'events.log'),
        Array.from({ length: 1200 }, (_, index) => `old ${index}\n`).join(''),
    );
    const events = new Events(folder);
    void events.add('a');
    await events.add('b');

    const lines = await events.read();
    assert.equal(lines.length, 500);
    assert.match(lines.at(-2)!, /^\d{4}-\d\d-\d\dT[\d:.]+Z a$/);
    assert.match(lines.at(-1)!, / b$/);
    assert.equal(lines.at(-3), 'old 1199');
});

await test('events that cannot be written stop nothing', async () => {
    const events = new Events(join(tmpdir(), 'não-existe', 'nada'));

    await events.add('a');
    assert.deepEqual(await events.read(), []);
});

await test('an error is described without its message or folders', () => {
    const error = Object.assign(new TypeError('segredo de ana@example.com'), {
        code: 'ENOENT',
        stack: [
            'TypeError: segredo de ana@example.com',
            '    at run (file:///C:/Users/Ana/app/helper/src/ai/claude.ts:12:3)',
            '    at C:\\Users\\Ana\\app\\helper\\src\\worker.ts:7:1',
            '    at node:internal/process:1:1',
        ].join('\n'),
    });

    assert.equal(
        describeError(error),
        'TypeError ENOENT ai/claude.ts:12 worker.ts:7',
    );
    assert.equal(describeError('segredo'), 'unknown');
});

await test(
    'only one copy works at a time',
    { skip: process.platform !== 'win32' },
    async () => {
        const name = `candidaturas-test-${process.pid}`;
        const first = await takeLock(name);
        assert.ok(first);
        assert.equal(await takeLock(name), null);
        assert.ok(await takeLock(`${name}-other`));

        first.release();
        assert.ok(await takeLock(name));
    },
);

await test('every text the Windows program asks for exists', () => {
    const folder = new URL('../windows/', import.meta.url);
    const keys = readdirSync(folder)
        .filter((file) => file.endsWith('.cs'))
        .flatMap((file) =>
            Array.from(
                readFileSync(new URL(file, folder), 'utf8').matchAll(
                    /"((?:window|host|start)\.[a-z_]+)"/g,
                ),
                ([, key = '']) => key,
            ),
        )
        .filter((key) => key !== 'window.state_');
    const states = ['connected', 'working', 'paused', 'attention', 'offline'];

    assert.ok(keys.length > 20);

    for (const key of [...keys, ...states.map((s) => `window.state_${s}`)]) {
        assert.ok(key in messages, key);
    }
});
