import assert from 'node:assert/strict';
import test from 'node:test';
import { factRows } from '../../resources/js/lib/kit.ts';

const facts = {
    contact: {
        name: 'Ana Exemplo',
        email: 'ana@example.com',
        phone: null,
        location: 'Lisboa',
    },
    links: [{ label: 'Portefólio', url: 'https://example.com/ana' }],
    preferences: {
        salary_amount: 42000,
        salary_period: 'year',
        notice_period_days: 0,
        right_to_work_eu: null,
    },
};

await test('the kit has each fact ready to copy', () => {
    assert.deepEqual(factRows(facts), [
        { label: 'Nome', value: 'Ana Exemplo' },
        { label: 'Email', value: 'ana@example.com' },
        { label: 'Localização', value: 'Lisboa' },
        { label: 'Portefólio', value: 'https://example.com/ana' },
        // No notice is an answer too.
        { label: 'Aviso prévio (dias)', value: '0' },
        { label: 'Salário bruto pretendido por ano (€)', value: '42000' },
    ]);
});

await test('what the profile does not say is shown as missing', () => {
    const rows = factRows({
        ...facts,
        links: [],
        preferences: {
            salary_amount: null,
            salary_period: null,
            notice_period_days: null,
            right_to_work_eu: null,
        },
    });

    assert.deepEqual(rows.slice(-2), [
        { label: 'Aviso prévio (dias)', value: null },
        { label: 'Salário bruto pretendido (€)', value: null },
    ]);
});
