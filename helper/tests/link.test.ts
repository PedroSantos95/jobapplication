import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import test from 'node:test';
import { WindowsLinkStore } from '../src/link.ts';

await test(
    'the link is kept in Windows Credential Manager',
    { skip: process.platform !== 'win32' },
    async (context) => {
        // A name of its own, so it never touches a real link.
        const store = new WindowsLinkStore(`candidaturas-test-${randomUUID()}`);
        context.after(() => store.clear());
        const link = { server: 'https://example.test', token: 'x'.repeat(64) };

        assert.equal(await store.read(), null);
        await store.write(link);
        assert.deepEqual(await store.read(), link);
        await store.clear();
        assert.equal(await store.read(), null);
    },
);
