import assert from 'node:assert/strict';
import test from 'node:test';
import {
    addDays,
    dayOf,
    formatDay,
    formatMoment,
    toDateTimeInput,
    today,
} from '../../resources/js/lib/dates.ts';

await test('days follow Lisbon, not UTC', (context) => {
    const cases = [
        ['2027-01-05T09:30:00Z', '2027-01-05'],
        ['2027-07-31T22:59:59Z', '2027-07-31'],
        ['2027-07-31T23:00:00Z', '2027-08-01'],
        ['2027-12-31T23:59:59Z', '2027-12-31'],
    ];

    for (const [now, day] of cases) {
        context.mock.timers.enable({ apis: ['Date'], now: new Date(now) });

        assert.equal(today(), day);
        assert.equal(dayOf(now), day);

        context.mock.timers.reset();
    }
});

await test('days are shown as dd/mm/aaaa', () => {
    assert.equal(formatDay('2027-01-05'), '05/01/2027');
});

await test('moments show the day and time in Lisbon', () => {
    assert.equal(formatMoment('2027-01-05T09:30:00Z'), '05/01/2027, 09:30');
    assert.equal(formatMoment('2027-07-31T23:05:00Z'), '01/08/2027, 00:05');
});

await test('a field for day and time gets the time in Lisbon', () => {
    assert.equal(toDateTimeInput('2027-07-31T23:05:00Z'), '2027-08-01T00:05');
});

await test('days are added across months and the change of the clock', () => {
    assert.equal(addDays('2027-03-27', 7), '2027-04-03');
    assert.equal(addDays('2027-12-31', 1), '2028-01-01');
});
