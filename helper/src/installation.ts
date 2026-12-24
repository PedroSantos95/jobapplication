import { readFileSync } from 'node:fs';

/**
 * What the installer calls this copy. Everything it leaves on the computer
 * has this name, so that uninstalling finds it. A copy run from the
 * repository has no such file.
 */
export const installation = { id: readId() };

function readId(): string {
    let text: string;

    try {
        text = readFileSync(
            new URL('../../installation.json', import.meta.url),
            'utf8',
        );
    } catch {
        return 'candidaturas-helper';
    }

    const { id } = JSON.parse(text) as { id?: unknown };

    // It names a folder that is deleted when the helper is uninstalled.
    if (typeof id !== 'string' || !/^[a-z][a-z0-9-]{2,60}$/.test(id)) {
        throw new Error('The installation has no usable name.');
    }

    return id;
}
