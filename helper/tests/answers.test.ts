import assert from 'node:assert/strict';
import test from 'node:test';
import { answerFor } from '../src/forms/answers.ts';
import type { Known } from '../src/forms/answers.ts';
import type { Field } from '../src/forms/fields.ts';

const known: Known = {
    contact: {
        name: 'Ana Exemplo',
        email: 'ana@example.com',
        phone: '+351 910 000 000',
        location: 'Lisboa',
    },
    links: [],
    preferences: {
        salary_amount: 42000,
        salary_period: 'year',
        notice_period_days: 30,
        right_to_work_eu: true,
    },
    answers: [],
    saved_answers: [],
};

const field = (question: string, more: Partial<Field> = {}): Field => ({
    question,
    kind: 'text',
    options: [],
    required: true,
    maxLength: null,
    values: [],
    refused: false,
    control: 'text',
    at: [0],
    ...more,
});
const choice = (question: string, options = ['Yes', 'No']) =>
    field(question, { kind: 'choice', options, control: 'select' });
const valuesOf = (asked: Field, more: Partial<Known> = {}) =>
    answerFor(asked, { ...known, ...more })?.values ?? null;

await test('only questions that ask exactly for it are answered', () => {
    for (const [asked, values] of [
        [field('Email'), ['ana@example.com']],
        [field('Nome completo'), ['Ana Exemplo']],
        [field('Email do seu gestor'), null],
        [field('Expected annual gross salary (EUR)'), ['42000']],
        // Which currency, or gross or net, would be a guess.
        [field('Expected annual salary'), null],
        [field('Expected annual gross salary'), null],
        [field('Expected monthly gross salary (EUR)'), null],
        [field('Current annual gross salary (EUR)'), null],
        [field('Notice period (in days)'), ['30']],
        [field('Notice period'), null],
        [field('Notice period (in weeks)'), null],
        [choice('Do you have the right to work in Portugal?'), ['Yes']],
        [choice('Do you have the right to work in the United Kingdom?'), null],
        [choice('Do you need a visa to work in Portugal?'), null],
        [
            choice('Tem autorização para trabalhar em Portugal?', [
                'Sim',
                'Não',
            ]),
            ['Sim'],
        ],
        [choice('Gender', ['Female', 'Male']), null],
        [field('Date of birth'), null],
        [field('Years of experience with PHP', { kind: 'number' }), null],
    ] as [Field, string[] | null][]) {
        assert.deepEqual(valuesOf(asked), values, asked.question);
    }
});

await test('no right to work in the Union says nothing about Portugal', () => {
    const preferences = { ...known.preferences, right_to_work_eu: false };

    assert.deepEqual(
        valuesOf(choice('Are you authorized to work in the EU?'), {
            preferences,
        }),
        ['No'],
    );
    assert.equal(
        valuesOf(choice('Are you authorized to work in Portugal?'), {
            preferences,
        }),
        null,
    );
});

await test('nothing is written for what the person did not say', () => {
    const preferences = {
        salary_amount: null,
        salary_period: null,
        notice_period_days: null,
        right_to_work_eu: null,
    };

    for (const asked of [
        field('Expected annual gross salary (EUR)'),
        field('Notice period (in days)'),
        choice('Do you have the right to work in Portugal?'),
    ]) {
        assert.equal(valuesOf(asked, { preferences }), null, asked.question);
    }
});

await test('an answer is used only for the same question, while it still fits', () => {
    const saved = (question: string, kind: Field['kind'], value: string) => ({
        saved_answers: [{ question, kind, values: [value] }],
    });

    assert.deepEqual(
        valuesOf(
            field('Anos de experiência com PHP?*', { kind: 'number' }),
            saved('anos de experiencia com php', 'number', '5'),
        ),
        ['5'],
    );
    assert.equal(
        valuesOf(
            field('Anos de experiência com Go', { kind: 'number' }),
            saved('Anos de experiência com PHP', 'number', '5'),
        ),
        null,
    );
    assert.equal(
        valuesOf(
            choice('Nível de inglês', ['B2', 'C1']),
            saved('Nível de inglês', 'choice', 'Fluente'),
        ),
        null,
    );
});

await test('an answer written by hand serves any kind it fits, but never ticks a box', () => {
    const more = (question: string, value: string) => ({
        saved_answers: [{ question, kind: 'text' as const, values: [value] }],
    });

    for (const [asked, value, values] of [
        [field('Anos de PHP', { kind: 'number' }), '5', ['5']],
        [field('Anos de PHP', { kind: 'number' }), 'cinco', null],
        [choice('Tem carta de condução?', ['Sim', 'Não']), 'Sim', ['Sim']],
        [choice('Tem carta de condução?', ['Sim', 'Não']), 'Claro', null],
        [field('Aceito os termos', { kind: 'agreement' }), 'yes', null],
    ] as [Field, string, string[] | null][]) {
        assert.deepEqual(
            valuesOf(asked, more(asked.question, value)),
            values,
            asked.question,
        );
    }

    // One given to the same kind of question comes first.
    assert.deepEqual(
        valuesOf(field('Anos de PHP', { kind: 'number' }), {
            saved_answers: [
                { question: 'Anos de PHP', kind: 'text', values: ['5'] },
                { question: 'Anos de PHP', kind: 'number', values: ['6'] },
            ],
        }),
        ['6'],
    );
});

await test('the answer for this application comes before the profile', () => {
    const answers = [
        { question: 'Email', kind: 'text' as const, values: ['a@example.com'] },
    ];

    assert.deepEqual(answerFor(field('Email'), { ...known, answers }), {
        values: ['a@example.com'],
        source: 'answered',
    });
});
