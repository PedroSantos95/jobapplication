import assert from 'node:assert/strict';
import test from 'node:test';
import { taskError } from '../../resources/js/lib/helperTasks.ts';
import { taskMessage, taskProblem } from '../../resources/js/lib/linkedin.ts';

const task = (state, type = 'linkedin_connect', error_code = null) => ({
    type,
    state,
    error_code,
});

await test('the page says what the helper is doing', () => {
    assert.equal(taskMessage(null), null);
    assert.equal(taskMessage(task('queued')), 'linkedin.waiting');
    assert.equal(taskMessage(task('running')), 'linkedin.connecting');
    assert.equal(
        taskMessage(task('running', 'linkedin_disconnect')),
        'linkedin.disconnecting',
    );
    assert.equal(taskMessage(task('succeeded')), null);
});

await test('only a stopped attempt shows a problem', () => {
    const stopped = task('waiting_for_user', undefined, 'browser_missing');

    assert.equal(taskProblem(stopped), 'browser_missing');
    assert.equal(taskProblem(task('queued', undefined, 'helper_lost')), null);
    assert.equal(taskProblem(null), null);
});

await test('each browser and LinkedIn problem has a text of its own', () => {
    const codes = [
        'browser_missing',
        'browser_closed',
        'browser_error',
        'address_not_allowed',
        'linkedin_captcha',
        'linkedin_security_check',
        'linkedin_warning',
        'linkedin_signed_out',
        'linkedin_sign_in_page',
        'from_the_future',
    ];

    assert.equal(new Set(codes.map(taskError)).size, codes.length);
});
