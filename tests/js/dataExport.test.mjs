import assert from 'node:assert/strict';
import test from 'node:test';
import { formatSize } from '../../resources/js/lib/dataExport.ts';

await test('the size of a file is short and never zero', () => {
    assert.equal(formatSize(20), '1 KB');
    assert.equal(formatSize(340 * 1024), '340 KB');
    assert.equal(formatSize(1024 * 1024 - 1), '1 MB');
    assert.equal(formatSize(2.5 * 1024 * 1024), '2,5 MB');
});
