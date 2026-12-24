import assert from 'node:assert/strict';
import test from 'node:test';
import { taskError } from '../../resources/js/lib/helperTasks.ts';
import {
    describeSearch,
    foundText,
    searchMessage,
    taskMessage,
    taskProblem,
} from '../../resources/js/lib/linkedin.ts';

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
        'page_not_recognized',
        'linkedin_captcha',
        'linkedin_security_check',
        'linkedin_warning',
        'linkedin_signed_out',
        'linkedin_sign_in_page',
        'linkedin_unconfirmed',
        'from_the_future',
    ];

    const texts = codes.map((code) => taskError(code));
    assert.equal(new Set(texts).size, codes.length);
});

const search = (state, counts = {}) => ({
    location: null,
    remote: false,
    posted_within: null,
    counts: { created: 0, updated: 0, skipped: 0, ...counts },
    task: state && { state, error_code: null },
});

await test('a search says what it looks for', () => {
    assert.equal(describeSearch(search()), 'Em qualquer altura');
    assert.equal(
        describeSearch({
            location: 'Lisboa',
            remote: true,
            posted_within: 'week',
        }),
        'Lisboa · Só trabalho remoto · Última semana',
    );
});

await test('a search says how its last run went', () => {
    assert.equal(searchMessage(search(null)), null);
    assert.equal(searchMessage(search('queued')), 'linkedin_search.waiting');
    assert.equal(searchMessage(search('running')), 'linkedin_search.running');
    assert.equal(
        searchMessage(search('succeeded')),
        'linkedin_search.nothing_found',
    );
    assert.equal(searchMessage(search('failed')), null);
    assert.equal(foundText(search('succeeded')), '');

    const partial = search('waiting_for_user', { created: 2, skipped: 1 });
    assert.equal(searchMessage(partial), null);
    assert.equal(foundText(partial), 'Novas: 2. Atualizadas: 0. Ignoradas: 1.');
});
