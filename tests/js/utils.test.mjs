import assert from 'node:assert/strict';
import test from 'node:test';
import { cn, toUrl } from '../../resources/js/lib/utils.ts';

await test('toUrl returns a plain string unchanged', () => {
    assert.equal(toUrl('/dashboard'), '/dashboard');
});

await test('toUrl reads the url of a route definition', () => {
    assert.equal(
        toUrl({ url: '/settings/profile', method: 'get' }),
        '/settings/profile',
    );
});

await test('cn keeps the last conflicting Tailwind class', () => {
    assert.equal(cn('p-2', false, 'p-4'), 'p-4');
});
