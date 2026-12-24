import { parseServerAddress } from './address.ts';
import { installation } from './installation.ts';

/** What connects this computer to an account. The token is a secret. */
export type Link = { server: string; token: string };

export interface LinkStore {
    read(): Promise<Link | null>;
    write(link: Link): Promise<void>;
    clear(): Promise<void>;
}

/**
 * Keeps the link in Windows Credential Manager, where Windows encrypts it for
 * this person. Nothing is written to a file.
 */
export class WindowsLinkStore implements LinkStore {
    private readonly service: string;

    constructor(service = installation.id) {
        this.service = service;
    }

    async read(): Promise<Link | null> {
        const saved = await (await this.entry()).getPassword();

        if (!saved) {
            return null;
        }

        try {
            const { server, token } = JSON.parse(saved) as Partial<Link>;

            return typeof server === 'string' && typeof token === 'string'
                ? { server: parseServerAddress(server), token }
                : null;
        } catch {
            // The original error could quote the token.
            return null;
        }
    }

    async write({ server, token }: Link): Promise<void> {
        await (
            await this.entry()
        ).setPassword(JSON.stringify({ server, token }));
    }

    async clear(): Promise<void> {
        await (await this.entry()).deletePassword();
    }

    /** Loaded only when used, so tests on other systems do not need it. */
    private async entry() {
        const { AsyncEntry } = await import('@napi-rs/keyring');

        return new AsyncEntry(this.service, 'link');
    }
}
