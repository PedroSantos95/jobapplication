import { hostname } from 'node:os';
import { AddressError, parseServerAddress } from './address.ts';
import { ForbiddenError, InvalidCodeError, linkComputer } from './api.ts';
import { helperVersion } from './index.ts';
import type { LinkStore } from './link.ts';
import { t } from './text.ts';

/** Link this computer with a code. Returns what went wrong, in words. */
export async function linkWithCode(
    store: LinkStore,
    address: string,
    askCode: () => Promise<string>,
): Promise<string | null> {
    let server: string;

    try {
        server = parseServerAddress(address);
    } catch (error) {
        return t(
            error instanceof AddressError && error.reason === 'insecure'
                ? 'address.insecure'
                : 'address.invalid',
        );
    }

    try {
        await store.write(
            await linkComputer(server, {
                code: (await askCode()).trim().slice(0, 32) || '-',
                name: hostname().slice(0, 100) || 'Windows',
                version: helperVersion,
            }),
        );
    } catch (error) {
        return error instanceof InvalidCodeError
            ? t('link.invalid_code')
            : error instanceof ForbiddenError
              ? t('link.forbidden')
              : t('link.failed', { server });
    }

    return null;
}
