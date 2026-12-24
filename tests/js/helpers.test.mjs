import assert from 'node:assert/strict';
import test from 'node:test';
import { aiNotice, aiOptions } from '../../resources/js/lib/ai.ts';
import {
    aiStatusTexts,
    hasNewHelper,
    versionNotice,
} from '../../resources/js/lib/helpers.ts';
import { taskError } from '../../resources/js/lib/helperTasks.ts';

await test('an old version is said, and louder when it gets no tasks', () => {
    const notice = (state, newer_version) =>
        versionNotice({ state, newer_version });

    assert.equal(notice('online', null), null);
    assert.match(notice('online', '9.8.7'), /versão nova.*9\.8\.7/);
    assert.match(notice('outdated', '9.8.7'), /já não recebe.*9\.8\.7/);
});

await test('a computer is new when it was not known', () => {
    const helper = { id: 2, name: 'x', version: null, last_seen_at: null };

    assert.equal(hasNewHelper([helper], [1]), true);
    assert.equal(hasNewHelper([helper], [1, 2]), false);
    assert.equal(hasNewHelper([], []), false);
});

await test('each AI problem has a text of its own', () => {
    const codes = [
        'ai_limit',
        'ai_signed_out',
        'ai_missing',
        'ai_timeout',
        'ai_error',
        'invalid_result',
        'helper_stopped',
        'helper_removed',
        'from_the_future',
    ];

    for (const ai of ['claude', 'codex']) {
        const texts = codes.map((code) => taskError(code, ai));
        assert.equal(new Set(texts).size, codes.length);
        assert.doesNotMatch(texts.join(' '), /:[a-z]/);
    }
});

await test('a problem names the AI it happened with, in the same words', () => {
    const claude = taskError('ai_signed_out', 'claude');
    const codex = taskError('ai_signed_out', 'codex');

    assert.match(codex, /Codex.*ChatGPT.*Iniciar sessão/);
    assert.equal(
        codex.replace('Codex', 'Claude Code').replace('ChatGPT', 'Claude'),
        claude,
    );
});

await test('a computer shows only what it said about each AI', () => {
    const texts = (ai_status) => aiStatusTexts({ ai_status });

    assert.deepEqual(texts(null), []);
    assert.deepEqual(texts({ claude: 'ready', codex: 'signed_out' }), [
        'Claude Code: pronto',
        'Codex: sem sessão iniciada',
    ]);
});

await test('the person chooses between the AIs they have', () => {
    const names = (choice, all) =>
        aiOptions(choice, all).map(({ value }) => value);

    assert.deepEqual(names({ default: 'claude', statuses: {} }), ['claude']);
    assert.deepEqual(
        names({
            default: 'claude',
            statuses: { claude: 'ready', codex: 'missing' },
        }),
        ['claude'],
    );
    assert.deepEqual(
        names({
            default: 'claude',
            statuses: { claude: 'ready', codex: 'signed_out' },
        }),
        ['claude', 'codex'],
    );
    // The chosen one stays, even when it is gone.
    assert.deepEqual(
        names({
            default: 'claude',
            statuses: { claude: 'missing', codex: 'ready' },
        }),
        ['claude', 'codex'],
    );
    assert.deepEqual(names({ default: 'claude', statuses: {} }, true), [
        'claude',
        'codex',
    ]);
});

await test('an AI that is not ready is said, with the one that is', () => {
    assert.equal(aiNotice('claude', {}), null);
    assert.equal(aiNotice('claude', { claude: 'ready' }), null);
    assert.doesNotMatch(aiNotice('claude', { claude: 'paused' }), /Codex/);
    assert.match(
        aiNotice('claude', { claude: 'missing', codex: 'ready' }),
        /O Codex está pronto/,
    );
});
