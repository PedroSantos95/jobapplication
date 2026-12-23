const LOCAL = new Set(['localhost', '127.0.0.1', '[::1]']);

export class AddressError extends Error {
    readonly reason: 'invalid' | 'insecure';

    constructor(reason: 'invalid' | 'insecure') {
        super(`The address is ${reason}.`);
        this.reason = reason;
    }
}

/**
 * The address of the web app, without a slash at the end. The token travels
 * to it, so it is HTTPS unless it is this computer.
 */
export function parseServerAddress(text: string): string {
    const url = URL.canParse(text) ? new URL(text) : null;

    if (
        url === null ||
        !['http:', 'https:'].includes(url.protocol) ||
        url.username !== '' ||
        url.password !== '' ||
        url.search !== '' ||
        url.hash !== ''
    ) {
        throw new AddressError('invalid');
    }

    if (url.protocol === 'http:' && !LOCAL.has(url.hostname)) {
        throw new AddressError('insecure');
    }

    return `${url.origin}${url.pathname}`.replace(/\/+$/, '');
}
