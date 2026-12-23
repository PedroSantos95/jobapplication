import assert from 'node:assert/strict';
import { readdir } from 'node:fs/promises';
import test from 'node:test';
import { readTaskSchema } from '../src/contracts.ts';

await test('every shared schema can be read and says which one it is', async () => {
    const folder = new URL('../../contracts/helper-tasks/', import.meta.url);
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
