import { existsSync } from 'node:fs';
import { rm } from 'node:fs/promises';
import { join } from 'node:path';
import type { BrowserContext, Page, Request } from 'playwright-core';
import { makePrivateFolder } from '../folder.ts';
import { BrowserError } from './errors.ts';

/**
 * Each profile is a separate browser, with its own sessions. `linkedin` has
 * the person's LinkedIn session, `visitor` is for public pages that must be
 * seen without any session, and `general` is for every other site.
 */
export type Profile = 'linkedin' | 'visitor' | 'general';

type Options = {
    findProgram?: () => string | null;

    /** Only tests hide the window. */
    headless?: boolean;
};

const OPEN_TIMEOUT_MS = 30_000;

/**
 * Opens the Edge or Chrome installed on this computer, as it is, in a visible
 * window. It never uses the profile of the person's everyday browser.
 */
export class Browsers {
    private readonly folder: string;
    private readonly findProgram: () => string | null;
    private readonly headless: boolean;

    constructor(folder: string, options: Options = {}) {
        this.folder = folder;
        this.findProgram = options.findProgram ?? installedBrowser;
        this.headless = options.headless ?? false;
    }

    isInstalled(): boolean {
        return this.findProgram() !== null;
    }

    /**
     * Open a window that can only go to these hosts and their subdomains. It
     * closes when the signal says so.
     */
    async open(
        profile: Profile,
        hosts: string[],
        signal: AbortSignal,
    ): Promise<BrowserWindow> {
        const program = this.findProgram();

        if (program === null) {
            throw new BrowserError('browser_missing');
        }

        // Playwright would print what it exchanges with the browser, which
        // includes cookies and what the person types.
        for (const name of ['DEBUG', 'DEBUG_FILE', 'PWDEBUG']) {
            delete process.env[name];
        }

        await makePrivateFolder(this.folder);
        const { chromium } = await import('playwright-core');
        signal.throwIfAborted();
        const context = await chromium.launchPersistentContext(
            this.profileFolder(profile),
            {
                executablePath: program,
                headless: this.headless,
                chromiumSandbox: true,
                viewport: null,
                acceptDownloads: false,
                timeout: OPEN_TIMEOUT_MS,
                // The helper closes the window itself when it stops.
                handleSIGINT: false,
                handleSIGTERM: false,
                handleSIGHUP: false,
            },
        );

        return BrowserWindow.guard(context, hosts, signal);
    }

    /** Delete a profile with its sessions. Fails while its window is open. */
    async forget(profile: Profile): Promise<void> {
        await rm(this.profileFolder(profile), {
            recursive: true,
            force: true,
            maxRetries: 5,
            retryDelay: 200,
        });
    }

    private profileFolder(profile: Profile): string {
        return join(this.folder, 'browser', profile);
    }
}

export class BrowserWindow {
    private readonly context: BrowserContext;
    private readonly hosts: string[];
    private closed = false;

    private constructor(context: BrowserContext, hosts: string[]) {
        this.context = context;
        this.hosts = hosts;
    }

    static async guard(
        context: BrowserContext,
        hosts: string[],
        signal: AbortSignal,
    ): Promise<BrowserWindow> {
        const window = new BrowserWindow(context, hosts);
        const close = () => void window.close();
        context.once('close', () => {
            window.closed = true;
            signal.removeEventListener('abort', close);
        });

        try {
            await window.refuseOtherHosts();
        } catch (error) {
            await window.close();

            throw error;
        }

        signal.addEventListener('abort', close, { once: true });

        if (signal.aborted) {
            await window.close();
            signal.throwIfAborted();
        }

        return window;
    }

    /** By the person, or because the helper stopped. */
    get isClosed(): boolean {
        return this.closed || this.context.pages().length === 0;
    }

    pages(): Page[] {
        return this.context.pages();
    }

    /** The first tab, or a new one. */
    async page(): Promise<Page> {
        return this.context.pages()[0] ?? (await this.context.newPage());
    }

    /**
     * Go to an address and wait for the page. Returns the HTTP status, or
     * null when there was no answer to read it from.
     */
    async visit(page: Page, url: string): Promise<number | null> {
        this.ensureAllowed(url);
        const response = await page.goto(url, {
            waitUntil: 'domcontentloaded',
            timeout: OPEN_TIMEOUT_MS,
        });
        this.ensureAllowed(page.url());

        return response?.status() ?? null;
    }

    async close(): Promise<void> {
        this.closed = true;
        await this.context.close().catch(() => undefined);
    }

    private ensureAllowed(url: string): void {
        if (!isAllowedAddress(url, this.hosts)) {
            throw new BrowserError('address_not_allowed');
        }
    }

    /**
     * Pages may load what they need from other hosts, but no tab goes there.
     * Playwright does not stop a redirect before it is followed, so that one
     * is left as soon as it is seen.
     */
    private async refuseOtherHosts(): Promise<void> {
        await this.context.route(
            (url) => !isAllowedAddress(url.href, this.hosts),
            (route) =>
                opensInTab(route.request())
                    ? route.abort('blockedbyclient')
                    : route.continue(),
        );
        this.context.on('request', (request) => {
            if (
                request.redirectedFrom() !== null &&
                opensInTab(request) &&
                !isAllowedAddress(request.url(), this.hosts)
            ) {
                void request
                    .frame()
                    .page()
                    .goto('about:blank')
                    .catch(() => undefined);
            }
        });
    }
}

/** HTTPS on one of the hosts or their subdomains. HTTP only on this computer. */
export function isAllowedAddress(address: string, hosts: string[]): boolean {
    if (!URL.canParse(address)) {
        return false;
    }

    const { protocol, hostname, href } = new URL(address);
    const local = hostname === '127.0.0.1' || hostname === 'localhost';

    return (
        href === 'about:blank' ||
        ((protocol === 'https:' || (protocol === 'http:' && local)) &&
            hosts.some(
                (host) => hostname === host || hostname.endsWith(`.${host}`),
            ))
    );
}

/** Whether a request changes the address of a tab, and not of a frame in it. */
function opensInTab(request: Request): boolean {
    if (!request.isNavigationRequest()) {
        return false;
    }

    try {
        return request.frame().parentFrame() === null;
    } catch {
        // A new tab that has no page yet.
        return true;
    }
}

/** Edge comes with Windows, so it is the first choice. */
function installedBrowser(): string | null {
    const folders = ['ProgramFiles(x86)', 'ProgramFiles', 'LOCALAPPDATA']
        .map((name) => process.env[name])
        .filter((folder) => folder !== undefined);
    const programs = [
        ['Microsoft', 'Edge', 'Application', 'msedge.exe'],
        ['Google', 'Chrome', 'Application', 'chrome.exe'],
    ];

    return (
        programs
            .flatMap((parts) => folders.map((folder) => join(folder, ...parts)))
            .find((path) => existsSync(path)) ?? null
    );
}
