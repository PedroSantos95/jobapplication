import { createHash } from 'node:crypto';
import { createServer } from 'node:net';
import { homedir } from 'node:os';
import { installation } from './installation.ts';

/**
 * Keep a second copy of the helper from working for the same person. Returns
 * null when there is one already. Windows frees the name when the process
 * ends, however it ends.
 */
export async function takeLock(
    name = installation.id,
): Promise<{ release: () => void } | null> {
    const person = createHash('sha256').update(homedir()).digest('hex');
    const server = createServer((connection) => connection.destroy());

    return new Promise((resolve) => {
        server.once('error', () => resolve(null));
        server.listen(`\\\\.\\pipe\\${name}-${person.slice(0, 16)}`, () => {
            server.unref();
            resolve({ release: () => server.close() });
        });
    });
}
