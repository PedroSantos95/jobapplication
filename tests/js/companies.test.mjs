import assert from 'node:assert/strict';
import test from 'node:test';
import { companySummary, foundText } from '../../resources/js/lib/companies.ts';

await test('a company says its service, jobs and last import', () => {
    const company = {
        id: 1,
        name: 'Exemplo',
        source: 'greenhouse',
        url: 'https://boards.greenhouse.io/exemplo',
        open_jobs: 3,
        importing: false,
        finished_at: null,
        problem: null,
    };

    assert.equal(companySummary(company), 'Greenhouse · Ofertas abertas: 3');
    assert.match(
        companySummary({ ...company, finished_at: '2027-01-15T12:00:00Z' }),
        /Última importação: 15\/01\/2027, 12:00$/,
    );
});

await test('a page says how many of its jobs would be imported', () => {
    const found = { name: 'Exemplo', source: 'lever', total: 12, wanted: 2 };

    assert.equal(
        foundText(found),
        'Ofertas abertas: 12. Em Portugal ou remotas: 2.',
    );
    assert.match(foundText({ ...found, total: 0, wanted: 0 }), /não tem/);
});
