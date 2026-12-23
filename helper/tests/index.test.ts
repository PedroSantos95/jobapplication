import assert from 'node:assert/strict';
import test from 'node:test';
import { helperVersion } from '../src/index.ts';

await test('the helper knows its version', () => {
    assert.match(helperVersion, /^\d+\.\d+\.\d+$/);
});
