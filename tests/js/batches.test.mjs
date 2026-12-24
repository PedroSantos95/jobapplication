import assert from 'node:assert/strict';
import test from 'node:test';
import {
    countStates,
    countsText,
    heldBy,
    isGoing,
    splitJobs,
} from '../../resources/js/lib/batches.ts';

const job = (id, values = {}) => ({
    id,
    closed_at: null,
    expired: false,
    application_id: null,
    ...values,
});

await test('closed jobs and those with an application stay out, with the reason', () => {
    const { ready, leftOut } = splitJobs([
        job(1),
        job(2, { closed_at: '2027-01-01T00:00:00Z' }),
        job(3, { expired: true }),
        job(4, { application_id: 9 }),
        // What the person already has says more.
        job(5, { application_id: 9, expired: true }),
    ]);

    assert.deepEqual(
        ready.map(({ id }) => id),
        [1],
    );
    assert.deepEqual(
        leftOut.map(({ job: { id }, reason }) => [id, reason]),
        [
            [2, 'closed'],
            [3, 'closed'],
            [4, 'has_application'],
            [5, 'has_application'],
        ],
    );
});

await test('the counts say what needs the person first', () => {
    const counts = countStates(
        ['waiting', 'to_review', 'waiting', 'approved'].map((state) => ({
            state,
        })),
    );

    assert.deepEqual(counts, { waiting: 2, to_review: 1, approved: 1 });
    assert.equal(countsText(counts), '1 por rever · 2 em fila · aprovadas: 1');
    assert.equal(isGoing(counts), true);
    assert.equal(isGoing({ to_review: 3, stopped: 1 }), false);
});

await test('each AI that is not ready is named once', () => {
    const item = (id, state, ai, waits) => ({
        state,
        task: { id, ai_provider: ai, waits_for_ai: waits },
    });

    assert.deepEqual(
        heldBy([
            item('a', 'waiting', 'claude', true),
            item('b', 'waiting', 'claude', true),
            item('c', 'waiting', 'codex', false),
            item('d', 'stopped', 'codex', true),
            { state: 'to_review', task: null },
        ]).map(({ id }) => id),
        ['a'],
    );
});
