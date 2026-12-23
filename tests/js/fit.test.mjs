import assert from 'node:assert/strict';
import test from 'node:test';
import {
    citedFact,
    conflictText,
    matches,
    missing,
    scoreLabel,
    toConfirm,
} from '../../resources/js/lib/fit.ts';

const job = {
    location: 'Porto',
    country: 'PT',
    work_mode: 'on_site',
    salary_min: null,
    salary_max: null,
    salary_currency: null,
    salary_period: null,
};
const requirement = (text, status, more = {}) => ({
    text,
    status,
    quote: text,
    importance: 'required',
    fact_ids: [],
    ...more,
});

await test('a score of zero is a score, and no score is not zero', () => {
    assert.equal(scoreLabel({ score: 0 }), '0 em 100');
    assert.equal(scoreLabel({ score: null }), 'Sem pontuação');
});

await test('requirements go to one list each, what is demanded first', () => {
    const fit = {
        confirm: ['salary_unknown'],
        questions: [{ text: 'Há prevenção?', quote: null }],
        requirements: [
            requirement('Vue', 'met', { importance: 'preferred' }),
            requirement('PHP', 'partial'),
            requirement('Go', 'missing'),
            requirement('Bases técnicas', 'unclear'),
            requirement('Inventado', 'unclear', { quote: null }),
        ],
    };
    const texts = (list) => list.map((item) => item.text);

    assert.deepEqual(texts(matches(fit)), ['PHP', 'Vue']);
    assert.deepEqual(texts(missing(fit)), ['Go']);
    assert.deepEqual(texts(toConfirm(fit, job)), [
        'Salário: não está nos dados da oferta.',
        'Bases técnicas: o anúncio não é claro.',
        'Inventado: não encontrámos este ponto no anúncio.',
        'Há prevenção?',
    ]);
});

await test('a conflict names what the job says', () => {
    assert.match(
        conflictText({ code: 'place_excluded', blocking: true }, job),
        /em Porto, Portugal,/,
    );
    assert.match(
        conflictText({ code: 'work_mode', blocking: true }, job),
        /«Presencial»/,
    );
});

await test('an achievement is cited with its job', () => {
    const facts = {
        a: { kind: 'achievement', parent_id: 'b', data: { text: 'Fez X' } },
        b: {
            kind: 'experience',
            parent_id: null,
            data: {
                role: 'Programadora',
                employer: 'Empresa',
                start: '2021-03',
                end: null,
            },
        },
        d: {
            kind: 'language',
            parent_id: null,
            data: { name: 'Inglês', level: 'C1' },
        },
        e: { kind: 'contact', parent_id: null, data: { location: 'Lisboa' } },
    };

    assert.equal(citedFact('a', facts), 'Fez X (Programadora · Empresa)');
    assert.equal(
        citedFact('b', facts),
        'Programadora · Empresa · 03/2021 – atualmente',
    );
    assert.equal(citedFact('d', facts), 'Inglês · C1 · Avançado');
    assert.equal(citedFact('e', facts), 'Lisboa');
    assert.equal(citedFact('c', facts), '');
});
