import assert from 'node:assert/strict';
import test from 'node:test';
import {
    canAsk,
    paragraphText,
    stoppedReason,
} from '../../resources/js/lib/applications.ts';

await test('a full profile and a linked computer are needed to ask', () => {
    assert.equal(canAsk({ missing: [], helper: 'ready' }), true);
    // The request waits in the queue.
    assert.equal(canAsk({ missing: [], helper: 'away' }), true);
    assert.equal(canAsk({ missing: [], helper: 'none' }), false);
    assert.equal(canAsk({ missing: ['summary'], helper: 'ready' }), false);
});

await test('sentences make one paragraph', () => {
    assert.equal(
        paragraphText([
            { text: 'Uma frase.', fact_ids: [] },
            { text: 'Outra.', fact_ids: ['a'] },
        ]),
        'Uma frase. Outra.',
    );
});

await test('a request that ended without a version says why', () => {
    for (const state of ['queued', 'running', 'succeeded']) {
        assert.equal(stoppedReason({ state, error_code: 'helper_lost' }), null);
    }

    assert.equal(stoppedReason(null), null);
    assert.equal(
        stoppedReason({ state: 'cancelled', error_code: null }),
        'O pedido foi cancelado.',
    );
    assert.match(
        stoppedReason({ state: 'waiting_for_user', error_code: 'ai_limit' }),
        /limite de utilização/,
    );
});
