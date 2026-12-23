import assert from 'node:assert/strict';
import test from 'node:test';
import { feedResult, lastChangeText } from '../../resources/js/lib/admin.ts';

const counts = { read: 0, created: 0, updated: 0, closed: 0, skipped: 0 };

await test('a run is complete, incomplete or failed', () => {
    assert.equal(feedResult({ problem: null, counts }), 'complete');
    assert.equal(
        feedResult({ problem: 'unreachable', counts: { ...counts, read: 3 } }),
        'partial',
    );
    assert.equal(feedResult({ problem: 'refused', counts }), 'failed');
    assert.equal(feedResult({ problem: 'refused', counts: null }), 'failed');
});

await test('a switch says who last moved it', () => {
    assert.equal(lastChangeText(null), 'Nunca foi alterada.');
    assert.match(
        lastChangeText({
            enabled: true,
            by: 'Ana',
            at: '2027-01-15T12:00:00Z',
        }),
        /ligada por Ana em 15\/01\/2027, 12:00/,
    );
    assert.match(
        lastChangeText({
            enabled: false,
            by: null,
            at: '2027-01-15T12:00:00Z',
        }),
        /desligada por uma conta já apagada/,
    );
});
