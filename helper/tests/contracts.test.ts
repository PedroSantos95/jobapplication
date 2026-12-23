import assert from 'node:assert/strict';
import { readdir } from 'node:fs/promises';
import test from 'node:test';
import { strictSchema } from '../src/ai/codex.ts';
import { readTaskSchema } from '../src/contracts.ts';
import { aiTasks } from '../src/tasks.ts';

const folder = new URL('../../contracts/helper-tasks/', import.meta.url);

await test('every shared schema can be read and says which one it is', async () => {
    let count = 0;

    for (const type of await readdir(folder)) {
        for (const version of await readdir(new URL(`${type}/`, folder))) {
            const files = await readdir(new URL(`${type}/${version}/`, folder));

            for (const file of new Set([
                'input.json',
                'result.json',
                ...files,
            ])) {
                const part = file.replace('.json', '') as 'input';
                const schema = await readTaskSchema(
                    type,
                    Number(version.slice(1)),
                    part,
                );

                assert.equal(
                    schema['$id'],
                    `urn:helper-tasks:${type}:${version}:${part}`,
                );
                assert.equal(schema['type'], 'object');
                count++;
            }
        }
    }

    assert.ok(count > 0);
});

/** What OpenAI accepts in a strict schema, by the kind of its value. */
const plain = new Set([
    'description',
    'type',
    'enum',
    'const',
    'required',
    'additionalProperties',
    '$ref',
    'pattern',
    'format',
    'minLength',
    'maxLength',
    'minimum',
    'maximum',
    'exclusiveMinimum',
    'exclusiveMaximum',
    'multipleOf',
    'minItems',
    'maxItems',
]);

function checkStrict(node: unknown, path: string): void {
    assert.ok(typeof node === 'object' && node !== null, path);
    const schema = node as Record<string, unknown>;

    if ('$ref' in schema) {
        assert.deepEqual(Object.keys(schema), ['$ref'], path);

        return;
    }

    assert.ok('type' in schema || 'anyOf' in schema, `${path} has no type`);

    if ([schema['type']].flat().includes('object')) {
        assert.equal(schema['additionalProperties'], false, path);
        assert.deepEqual(
            [...((schema['required'] ?? []) as string[])].sort(),
            Object.keys(schema['properties'] ?? {}).sort(),
            `${path} has optional properties`,
        );
    }

    for (const [key, value] of Object.entries(schema)) {
        const here = `${path}/${key}`;

        if (key === 'properties' || key === '$defs') {
            for (const [name, child] of Object.entries(value as object)) {
                checkStrict(child, `${here}/${name}`);
            }
        } else if (key === 'items') {
            checkStrict(value, here);
        } else if (key === 'anyOf') {
            (value as unknown[]).forEach((child, index) =>
                checkStrict(child, `${here}/${index}`),
            );
        } else {
            assert.ok(plain.has(key), `OpenAI does not accept ${here}`);
        }
    }
}

await test('every AI task has a result that Codex can be asked for', async () => {
    for (const [type, versions] of Object.entries(aiTasks)) {
        for (const version of Object.keys(versions).map(Number)) {
            const schema = strictSchema(
                await readTaskSchema(type, version, 'result'),
            );
            assert.equal(schema['type'], 'object', type);
            checkStrict(schema, `${type}/v${version}`);
        }
    }
});
