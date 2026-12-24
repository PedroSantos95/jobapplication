import assert from 'node:assert/strict';
import test from 'node:test';
import {
    fillProblem,
    fillStage,
    leftToAnswer,
} from '../../resources/js/lib/formFill.ts';
import { taskError, taskName } from '../../resources/js/lib/helperTasks.ts';

const task = (state, error_code = null) => ({ id: 'a', state, error_code });
const result = (outcome) => ({
    outcome,
    service: null,
    captcha: false,
    files: [],
    filled: [],
    left: [
        { question: 'GitHub', required: false },
        { question: '', required: true },
        { question: 'Salário', required: true },
    ],
});

await test('the panel shows what became of the form', () => {
    for (const [fill, stage] of [
        [{ task: null, result: null }, 'start'],
        [{ task: task('queued'), result: null }, 'queued'],
        [{ task: task('running'), result: null }, 'running'],
        [{ task: task('succeeded'), result: result('filled') }, 'open'],
        [{ task: task('succeeded'), result: result('captcha') }, 'open'],
        [{ task: null, result: result('account_required') }, 'open'],
        [{ task: null, result: result('form_not_found') }, 'failed'],
        [{ task: null, result: result('job_closed') }, 'failed'],
        [{ task: task('failed', 'browser_error'), result: null }, 'failed'],
    ]) {
        assert.equal(fillStage(fill), stage, JSON.stringify(fill));
    }
});

await test('a form that was not filled in says why', () => {
    assert.equal(fillProblem({ task: null, result: result('filled') }), null);
    assert.match(
        fillProblem({ task: null, result: result('captcha') }),
        /CAPTCHA/,
    );
    assert.equal(
        fillProblem({
            task: task('waiting_for_user', 'browser_missing'),
            result: null,
        }),
        taskError('browser_missing'),
    );
    assert.equal(taskName('fill_form'), 'Preencher formulário');
});

await test('required questions come first', () => {
    assert.deepEqual(
        leftToAnswer(result('filled')).map(({ question }) => question),
        ['', 'Salário', 'GitHub'],
    );
});
