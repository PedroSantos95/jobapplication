import assert from 'node:assert/strict';
import test from 'node:test';
import {
    countFilters,
    formatPlace,
    formatSalary,
    isSameSearch,
    siteOf,
    toFields,
    toQuery,
} from '../../resources/js/lib/jobs.ts';

const salary = (salary_min, salary_max, more = {}) =>
    formatSalary({
        salary_min,
        salary_max,
        salary_currency: 'EUR',
        salary_period: 'year',
        ...more,
    }).replace(/\u00a0/g, ' ');

await test('a salary is shown as a range, a limit or one amount', () => {
    assert.equal(salary('30000.00', '42000.00'), '30 000 € – 42 000 € por ano');
    assert.equal(salary('30000.00', null), 'A partir de 30 000 € por ano');
    assert.equal(salary(null, 42000), 'Até 42 000 € por ano');
    assert.equal(
        salary('12.50', '12.50', { salary_period: 'hour' }),
        '12,50 € por hora',
    );
});

await test('a salary without amount, currency or period is not shown', () => {
    assert.equal(salary(null, null), '');
    assert.equal(salary(1, 2, { salary_currency: null }), '');
    assert.equal(salary(1, 2, { salary_period: null }), '');
});

await test('a place names its country once', () => {
    assert.equal(
        formatPlace({ location: 'Porto', country: 'PT' }),
        'Porto, Portugal',
    );
    assert.equal(
        formatPlace({ location: 'Portugal', country: 'PT' }),
        'Portugal',
    );
    assert.equal(formatPlace({ location: null, country: null }), '');
});

await test('a link is shown by its site', () => {
    assert.equal(
        siteOf('https://www.empresa.example/vagas/1?a=b'),
        'empresa.example',
    );
});

await test('filters go to the address and back without the empty ones', () => {
    const filters = {
        q: 'laravel',
        work_mode: ['remote'],
        salary: 30000,
        unknown_salary: 1,
        applied: 0,
        closed: 1,
    };
    assert.deepEqual(toQuery(toFields({})), {});
    assert.deepEqual(toQuery(toFields(filters)), {
        q: 'laravel',
        work_mode: ['remote'],
        salary: '30000',
        unknown_salary: 1,
        applied: '0',
        closed: 1,
    });
    // Without a salary there is nothing to add the unknown ones to.
    assert.deepEqual(
        toQuery({ ...toFields({}), q: '  ', unknown_salary: true }),
        {},
    );
});

await test('the words and the unknown salaries do not count as filters', () => {
    assert.equal(countFilters({ q: 'php' }), 0);
    assert.equal(
        countFilters({ q: 'php', salary: 1, unknown_salary: 1, closed: 1 }),
        2,
    );
});

await test('a saved search is recognized by its filters', () => {
    assert.ok(isSameSearch({ q: 'php' }, { q: 'php' }));
    assert.ok(!isSameSearch({ q: 'php' }, { q: 'php', closed: 1 }));
});
