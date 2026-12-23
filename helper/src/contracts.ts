import { readFile } from 'node:fs/promises';

const folder = new URL('../../contracts/helper-tasks/', import.meta.url);

/**
 * Read a schema of the contract shared with the web app. The web app checks
 * inputs and results against the same files.
 */
export async function readTaskSchema(
    type: string,
    version: number,
    part: 'input' | 'result',
): Promise<Record<string, unknown>> {
    const file = new URL(`${type}/v${version}/${part}.json`, folder);

    return JSON.parse(await readFile(file, 'utf8')) as Record<string, unknown>;
}
