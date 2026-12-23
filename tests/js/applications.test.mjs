import assert from 'node:assert/strict';
import test from 'node:test';
import {
    boardColumns,
    canAsk,
    closedNotice,
    leftOutFacts,
    lineMark,
    paragraphText,
    stoppedReason,
    toEditable,
} from '../../resources/js/lib/applications.ts';

await test('a full profile and a linked computer are needed to ask', () => {
    assert.equal(canAsk({ missing: [], helper: 'ready' }), true);
    // The request waits in the queue.
    assert.equal(canAsk({ missing: [], helper: 'away' }), true);
    assert.equal(canAsk({ missing: [], helper: 'none' }), false);
    assert.equal(canAsk({ missing: ['summary'], helper: 'ready' }), false);
});

await test('sentences make one paragraph', () => {
    assert.equal(
        paragraphText([
            { text: 'Uma frase.', fact_ids: [] },
            { text: 'Outra.', fact_ids: ['a'] },
        ]),
        'Uma frase. Outra.',
    );
});

await test('a request that ended without a version says why', () => {
    for (const state of ['queued', 'running', 'succeeded']) {
        assert.equal(stoppedReason({ state, error_code: 'helper_lost' }), null);
    }

    assert.equal(stoppedReason(null), null);
    assert.equal(
        stoppedReason({ state: 'cancelled', error_code: null }),
        'O pedido foi cancelado.',
    );
    assert.match(
        stoppedReason({ state: 'waiting_for_user', error_code: 'ai_limit' }),
        /limite de utilização/,
    );
});

const facts = {
    job: {
        kind: 'experience',
        parent_id: null,
        data: { role: 'Programadora', employer: 'Empresa Um' },
    },
    faster: {
        kind: 'achievement',
        parent_id: 'job',
        data: { text: 'Reduziu o tempo de resposta em 40 por cento.' },
    },
    tests: {
        kind: 'achievement',
        parent_id: 'job',
        data: { text: 'Escreveu testes.' },
    },
    me: { kind: 'contact', parent_id: null, data: { name: 'Ana' } },
};

await test('a line says how it differs from its facts', () => {
    const mark = (text, ...fact_ids) => lineMark({ text, fact_ids }, facts);

    // Case and punctuation do not count.
    assert.equal(mark('escreveu testes', 'tests'), 'same');
    assert.equal(mark('Reduziu o tempo de resposta', 'faster'), 'shortened');
    assert.equal(
        mark('Cortou o tempo de resposta em 40 por cento', 'faster'),
        'reworded',
    );
    // A job has no text of its own to compare with.
    assert.equal(mark('Programou em PHP', 'job'), 'reworded');
    assert.equal(mark('Falo chinês'), 'unsourced');
});

const message = {
    greeting: 'Olá,',
    paragraphs: [
        [
            { text: 'Uma.', fact_ids: ['job'] },
            { text: 'Duas.', fact_ids: [] },
        ],
        [{ text: 'Três.', fact_ids: [] }],
    ],
    closing: 'Até já,',
    signature: 'Ana',
};
const content = {
    cv: {
        contact: { fact_id: 'me', name: 'Ana', email: 'ana@example.com' },
        summary: [],
        experiences: [
            {
                fact_id: 'job',
                role: 'Programadora',
                employer: 'Empresa Um',
                location: null,
                start: '2021-03',
                lines: [
                    { text: 'A', fact_ids: ['faster'] },
                    { text: 'B', fact_ids: ['faster'] },
                ],
            },
        ],
        projects: [],
        education: [],
        skills: [{ fact_id: 'php', name: 'PHP' }],
        languages: [],
        certifications: [],
        links: [],
    },
    letter: message,
    email: { subject: 'Assunto', ...message },
    missing_requirements: [],
};

await test('facts the CV does not use are left out, except the contacts', () => {
    assert.deepEqual(
        leftOutFacts({ content, facts }).map((fact) => fact.id),
        ['tests'],
    );
});

await test('the form gets plain text, and no facts of the lines', () => {
    const { cv, letter, email } = toEditable(content);

    assert.deepEqual(cv.experiences, [
        {
            fact_id: 'job',
            role: 'Programadora',
            employer: 'Empresa Um',
            location: '',
            lines: 'A\nB',
        },
    ]);
    assert.deepEqual(cv.skills, [{ fact_id: 'php', name: 'PHP' }]);
    assert.deepEqual(cv.contact, {
        name: 'Ana',
        email: 'ana@example.com',
        phone: '',
        location: '',
    });
    assert.equal(letter.body, 'Uma. Duas.\n\nTrês.');
    assert.equal(email.subject, 'Assunto');
});

await test('the board has a column for each state, and sending only when used', () => {
    const states = (items) => boardColumns(items).map((column) => column.state);

    assert.equal(states([]).length, 9);
    assert.equal(states([]).includes('sending'), false);
    assert.equal(states([{ state: 'sending' }]).includes('sending'), true);
    assert.deepEqual(
        boardColumns([
            { id: 1, state: 'sent' },
            { id: 2, state: 'draft' },
            { id: 3, state: 'sent' },
        ])
            .find((column) => column.state === 'sent')
            .applications.map((item) => item.id),
        [1, 3],
    );
});

await test('the page says why the texts cannot change', () => {
    assert.match(closedNotice('withdrawn'), /Desistiu/);
    assert.match(closedNotice('sending'), /a ser enviada/);
    assert.match(closedNotice('interview'), /já foi enviada/);
});
