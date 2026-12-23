import assert from 'node:assert/strict';
import test from 'node:test';
import {
    isActive,
    taskAi,
    taskError,
    taskName,
} from '../../resources/js/lib/helperTasks.ts';

await test('known types and codes have their own text', () => {
    assert.equal(taskName('ai_check'), 'Teste da IA');
    assert.equal(
        taskError('helper_lost', null),
        'O ajudante deixou de responder.',
    );
});

await test('a code from a newer helper gets a general text', () => {
    assert.equal(taskName('from_the_future'), 'Tarefa do ajudante');
    assert.equal(
        taskError('from_the_future', null),
        'O ajudante não conseguiu continuar.',
    );
});

await test('a task says which AI it uses and which model answered', () => {
    const text = (state, ai_provider, ai_model = null) =>
        taskAi({ state, ai_provider, ai_model });

    assert.equal(text('queued', null), null);
    assert.equal(text('queued', 'codex'), 'Codex');
    assert.equal(text('succeeded', 'codex'), 'Feita com o Codex');
    assert.equal(
        text('succeeded', 'claude', 'claude-falso'),
        'Feita com o Claude Code, modelo claude-falso',
    );
});

await test('only queued and running tasks change by themselves', () => {
    const active = [
        'queued',
        'running',
        'waiting_for_user',
        'succeeded',
        'failed',
        'cancelled',
    ].filter((state) => isActive({ state }));

    assert.deepEqual(active, ['queued', 'running']);
});
