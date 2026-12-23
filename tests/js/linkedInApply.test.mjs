import assert from 'node:assert/strict';
import test from 'node:test';
import { taskError } from '../../resources/js/lib/helperTasks.ts';
import {
    answerText,
    answerValues,
    emptyAnswer,
    stageOf,
} from '../../resources/js/lib/linkedInApply.ts';

const visit = (state, error_code = null) => ({ id: 'a', state, error_code });
const form = { files: ['cv'], fields: [] };

await test('the panel shows what the person can do now', () => {
    for (const [now, stage] of [
        [{ visit: null, outcome: null, form: null }, 'start'],
        [{ visit: visit('queued'), outcome: null, form: null }, 'queued'],
        // The form arrives before the end of the visit.
        [{ visit: visit('running'), outcome: null, form }, 'running'],
        [{ visit: visit('succeeded'), outcome: 'review', form }, 'review'],
        [
            { visit: visit('succeeded'), outcome: 'questions', form: null },
            'questions',
        ],
        // The task is deleted after some days, and the form is not.
        [{ visit: null, outcome: 'review', form }, 'review'],
        [
            { visit: visit('failed', 'form_changed'), outcome: null, form },
            'review',
        ],
        [
            { visit: visit('failed', 'limit_reached'), outcome: null, form },
            'start',
        ],
        [
            { visit: visit('succeeded'), outcome: 'job_closed', form: null },
            'start',
        ],
    ]) {
        assert.equal(stageOf(now), stage);
    }
});

const question = (kind, options = []) => ({
    question: 'x',
    kind,
    options,
    required: true,
    max_length: null,
    suggestion: ['sugerido'],
    refused: false,
});

await test('nothing is answered before the person answers', () => {
    for (const asked of [
        question('text'),
        question('number'),
        question('choice', ['Sim', 'Não']),
        question('multiple', ['Sim', 'Não']),
        question('agreement'),
    ]) {
        const empty = emptyAnswer(asked);

        assert.deepEqual(answerValues(asked, empty), []);
        assert.equal(empty.save, false);
    }
});

await test('answers go as the form has them', () => {
    const draft = {
        text: ' 1,5 ',
        option: '1',
        options: [true, false, true],
        agreed: true,
        save: false,
    };
    const options = ['A', 'B', 'C'];

    assert.deepEqual(answerValues(question('text'), draft), ['1,5']);
    assert.deepEqual(answerValues(question('number'), draft), ['1.5']);
    assert.deepEqual(answerValues(question('choice', options), draft), ['B']);
    assert.deepEqual(answerValues(question('multiple', options), draft), [
        'A',
        'C',
    ]);
    assert.deepEqual(answerValues(question('agreement'), draft), ['yes']);
});

await test('an answer is shown as one reads it', () => {
    assert.equal(answerText({ kind: 'text', values: [] }), 'Em branco');
    assert.equal(answerText({ kind: 'multiple', values: ['A', 'B'] }), 'A, B');
    assert.equal(
        answerText({ kind: 'agreement', values: [] }),
        'Por assinalar',
    );
    assert.equal(
        answerText({ kind: 'agreement', values: ['yes'] }),
        'Assinalado',
    );
});

await test('each reason not to submit has a text of its own', () => {
    const codes = [
        'approval_changed',
        'form_changed',
        'limit_reached',
        'not_allowed',
        'from_the_future',
    ];

    assert.equal(
        new Set(codes.map((code) => taskError(code, null))).size,
        codes.length,
    );
});
