import assert from 'node:assert/strict';
import test from 'node:test';
import { hasNewHelper, linkCommand } from '../../resources/js/lib/helpers.ts';
import { taskError } from '../../resources/js/lib/helperTasks.ts';

await test('the command to link names this address', () => {
    assert.equal(
        linkCommand('https://example.test'),
        'node helper/src/main.ts link https://example.test',
    );
});

await test('a computer is new when it was not known', () => {
    const helper = { id: 2, name: 'x', version: null, last_seen_at: null };

    assert.equal(hasNewHelper([helper], [1]), true);
    assert.equal(hasNewHelper([helper], [1, 2]), false);
    assert.equal(hasNewHelper([], []), false);
});

await test('each AI problem has a text of its own', () => {
    const codes = [
        'ai_limit',
        'ai_signed_out',
        'ai_missing',
        'ai_timeout',
        'ai_error',
        'invalid_result',
        'helper_stopped',
        'helper_removed',
        'from_the_future',
    ];

    assert.equal(new Set(codes.map(taskError)).size, codes.length);
});
