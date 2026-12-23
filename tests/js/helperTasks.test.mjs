import assert from 'node:assert/strict';
import test from 'node:test';
import {
    isActive,
    taskError,
    taskName,
} from '../../resources/js/lib/helperTasks.ts';

await test('known types and codes have their own text', () => {
    assert.equal(taskName('ai_check'), 'Teste da IA');
    assert.equal(taskError('helper_lost'), 'O ajudante deixou de responder.');
});

await test('a code from a newer helper gets a general text', () => {
    assert.equal(taskName('from_the_future'), 'Tarefa do ajudante');
    assert.equal(
        taskError('from_the_future'),
        'O ajudante não conseguiu continuar.',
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
