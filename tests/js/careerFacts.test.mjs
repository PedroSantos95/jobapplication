import assert from 'node:assert/strict';
import test from 'node:test';
import {
    englishName,
    factDetails,
    formatPeriod,
    toFormValue,
    toPayload,
} from '../../resources/js/lib/careerFacts.ts';

const fact = (kind, data) => ({
    id: '1',
    kind,
    parent_id: null,
    confirmed: true,
    data,
});

await test('preferences survive a round trip through the form', () => {
    const stored = {
        roles: ['Programadora', 'Analista'],
        locations: [],
        excluded_locations: ['Faro'],
        work_arrangement: 'remote',
        salary_amount: 42000,
        salary_period: 'year',
        notice_period_days: 0,
        right_to_work_eu: false,
    };
    const form = Object.fromEntries(
        Object.entries(stored).map(([key, value]) => [key, toFormValue(value)]),
    );

    assert.deepEqual(toPayload('preferences', form), {
        ...stored,
        salary_amount: '42000',
        notice_period_days: '0',
    });
});

await test('blank fields are sent as null and blank lines are dropped', () => {
    const payload = toPayload('preferences', { roles: ' A \n\n B ' });

    assert.deepEqual(payload.roles, ['A', 'B']);
    assert.equal(payload.right_to_work_eu, null);
    assert.equal(payload.salary_amount, null);
});

await test('periods show open and missing months', () => {
    const period = (start, end) =>
        formatPeriod(fact('education', { start, end }));

    assert.equal(period('2024-01', null), '01/2024 – atualmente');
    assert.equal(period('2020-09', '2023-06'), '09/2020 – 06/2023');
    assert.equal(period(null, '2023-06'), 'até 06/2023');
    assert.equal(period(null, null), '');
});

await test('details leave out what is not set', () => {
    assert.equal(
        factDetails(
            fact('certification', {
                issuer: null,
                issued: null,
                expires: '2028-03',
            }),
        ),
        'válida até 03/2028',
    );
});

await test('the name in English is optional', () => {
    assert.equal(
        englishName(fact('experience', { role: 'A', role_en: 'B' })),
        'B',
    );
    assert.equal(
        englishName(fact('certification', { name: 'A', name_en: null })),
        '',
    );
    // Written before there was one.
    assert.equal(englishName(fact('education', { qualification: 'A' })), '');
});
