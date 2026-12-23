import assert from 'node:assert/strict';
import test from 'node:test';
import { parseServerAddress } from '../src/address.ts';

await test('https and this computer are accepted', () => {
    assert.equal(
        parseServerAddress('https://app.example.test/'),
        'https://app.example.test',
    );
    assert.equal(
        parseServerAddress('https://example.test/app/'),
        'https://example.test/app',
    );

    for (const local of [
        'http://localhost:8000',
        'http://127.0.0.1:8000',
        'http://[::1]:8000',
    ]) {
        assert.equal(parseServerAddress(local), local);
    }
});

await test('http to another computer is refused', () => {
    for (const address of [
        'http://example.test',
        'http://localhost.example.test',
        'http://192.168.1.5',
    ]) {
        assert.throws(() => parseServerAddress(address), {
            reason: 'insecure',
        });
    }
});

await test('what is not the address of a site is refused', () => {
    for (const address of [
        '',
        'example.test',
        'ftp://example.test',
        'https://ana:x@example.test',
        'https://example.test?x=1',
    ]) {
        assert.throws(() => parseServerAddress(address), { reason: 'invalid' });
    }
});
