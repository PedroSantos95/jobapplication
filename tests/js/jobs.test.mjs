import assert from 'node:assert/strict';
import test from 'node:test';
import {
    formatPlace,
    formatSalary,
    siteOf,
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
