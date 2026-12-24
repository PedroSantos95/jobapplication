import assert from 'node:assert/strict';
import test from 'node:test';
import {
    automaticData,
    choicesFor,
    followUpKey,
    followUpTime,
} from '../../resources/js/lib/followUps.ts';

const empty = {
    application: { id: 4 },
    reminder_id: null,
    event_id: null,
    remind_on: null,
    note: null,
    interview_at: null,
    sent_at: null,
    waiting_days: null,
};
const interview = {
    ...empty,
    kind: 'interview',
    interview_at: '2027-07-20T09:30:00Z',
};
const own = { ...empty, kind: 'own', reminder_id: 7, remind_on: '2027-01-05' };
const waiting = {
    ...empty,
    kind: 'follow_up',
    event_id: 9,
    sent_at: '2027-07-31T23:30:00Z',
    waiting_days: 12,
};

await test('each one says when it is, in Lisbon', () => {
    assert.equal(followUpTime(interview), '20/07/2027, 10:30');
    assert.equal(followUpTime(own), 'Para 05/01/2027');
    assert.equal(followUpTime(waiting), 'Enviada em 01/08/2027, há 12 dias.');
    assert.equal(
        followUpTime({ ...waiting, waiting_days: 1 }),
        'Enviada em 01/08/2027, há 1 dia.',
    );
});

await test('interviews have nothing to decide and closing is done by changing the state', () => {
    assert.deepEqual(choicesFor(interview), []);
    assert.deepEqual(choicesFor(own), ['done', 'postponed', 'dismissed']);
    assert.deepEqual(choicesFor(waiting), ['done', 'postponed', 'dismissed']);
    assert.deepEqual(choicesFor({ ...waiting, kind: 'close' }), [
        'postponed',
        'dismissed',
    ]);
});

await test('only an automatic one says which sending it is about', () => {
    assert.deepEqual(automaticData(own), {});
    assert.deepEqual(automaticData(waiting), { kind: 'follow_up', event: 9 });
});

await test('two interviews of one application are apart', () => {
    assert.notEqual(
        followUpKey(interview),
        followUpKey({ ...interview, interview_at: '2027-07-21T09:30:00Z' }),
    );
});
