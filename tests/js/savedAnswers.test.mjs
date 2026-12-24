import assert from 'node:assert/strict';
import test from 'node:test';
import {
    toAnswerText,
    toAnswerValues,
} from '../../resources/js/lib/savedAnswers.ts';

await test('an answer typed by hand becomes what a form accepts', () => {
    for (const [kind, text, values] of [
        ['text', '  Duas\nlinhas ', ['Duas\nlinhas']],
        ['text', '   ', []],
        ['number', '2,5', ['2.5']],
        ['choice', 'Sim', ['Sim']],
        ['multiple', 'PHP\n\n Vue \n', ['PHP', 'Vue']],
    ]) {
        assert.deepEqual(toAnswerValues(kind, text), values, kind);
    }

    assert.equal(toAnswerText({ values: ['PHP', 'Vue'] }), 'PHP\nVue');
});
