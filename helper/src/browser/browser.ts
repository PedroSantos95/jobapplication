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

    /** Windows a task left for the person, by profile. */
    private readonly left = new Map<Profile, BrowserWindow>();

    constructor(folder: string, options: Options = {}) {
        this.folder = folder;
        this.findProgram = options.findProgram ?? installedBrowser;
        this.headless = options.headless ?? false;
    }

    isInstalled(): boolean {
        return this.findProgram() !== null;
    }

    /**
     * Leave a window for the person after its task ended, until they close it
     * or the signal does. Nothing else can use its profile meanwhile.
     */
    leave(profile: Profile, window: BrowserWindow, signal: AbortSignal): void {
        window.giveToPerson(signal);
        this.left.set(profile, window);
    }

    isLeftOpen(profile: Profile): boolean {
        return this.left.get(profile)?.isClosed === false;
    }

    async closeLeft(): Promise<void> {
        await Promise.all([...this.left.values()].map((left) => left.close()));
        this.left.clear();
    }

    /**
     * Open a window that can only go to these hosts and their subdomains, and
     * that asks nothing at all of the `never` ones. It closes when the signal
     * says so.
     */
    async open(
        profile: Profile,
        hosts: string[],
        signal: AbortSignal,
        never: string[] = [],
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

        return BrowserWindow.guard(context, hosts, signal, never);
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

    /**
     * Delete every profile, and close the windows left for the person, which
     * would hold theirs.
     */
    async forgetAll(): Promise<void> {
        await this.closeLeft();
        await rm(join(this.folder, 'browser'), {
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
    private readonly never: string[];
    private closed = false;
    private ofPerson = false;
    private closing: Promise<void> | null = null;

    /** A page tried to take a tab elsewhere. */
    private wentAway = false;
    private forgetSignal: () => void = () => undefined;

    private constructor(
        context: BrowserContext,
        hosts: string[],
        never: string[],
    ) {
        this.context = context;
        this.hosts = hosts;
        this.never = never;
    }

    static async guard(
        context: BrowserContext,
        hosts: string[],
        signal: AbortSignal,
        never: string[] = [],
    ): Promise<BrowserWindow> {
        const window = new BrowserWindow(context, hosts, never);
        context.once('close', () => {
            window.closed = true;
            window.forgetSignal();
        });

        try {
            await window.refuseOtherHosts();
        } catch (error) {
            await window.close();

            throw error;
        }

        window.closeOn(signal);

        if (signal.aborted) {
            await window.close();
            signal.throwIfAborted();
        }

        return window;
    }

    private closeOn(signal: AbortSignal): void {
        const close = () => void this.close();
        this.forgetSignal();
        this.forgetSignal = () => signal.removeEventListener('abort', close);
        signal.addEventListener('abort', close, { once: true });
    }

    /**
     * From now on the person uses it. They may go anywhere but to the `never`
     * hosts, and this program does nothing more in it.
     */
    giveToPerson(signal: AbortSignal): void {
        this.ofPerson = true;
        this.closeOn(signal);

        // Without this, the questions of a page would be answered with a no.
        this.context.on('dialog', () => undefined);

        // The browser may stay behind without a window and hold the profile.
        const watch = (page: Page) =>
            page.once('close', () => {
                if (this.isClosed) {
                    void this.close();
                }
            });
        this.context.pages().forEach(watch);
        this.context.on('page', watch);

        if (signal.aborted || this.isClosed) {
            void this.close();
        }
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
        this.wentAway = false;

        try {
            const response = await page.goto(url, {
                waitUntil: 'domcontentloaded',
                timeout: OPEN_TIMEOUT_MS,
            });
            this.ensureAllowed(page.url());

            return response?.status() ?? null;
        } catch (error) {
            // Leaving a redirect interrupts the visit in its own ways.
            throw this.wentAway
                ? new BrowserError('address_not_allowed')
                : error;
        }
    }

    /** Everyone who asks waits until the browser is gone. */
    close(): Promise<void> {
        this.closed = true;
        this.closing ??= this.context.close().catch(() => undefined);

        return this.closing;
    }

    private ensureAllowed(url: string): void {
        if (!this.mayOpen(url)) {
            throw new BrowserError('address_not_allowed');
        }
    }

    private mayOpen(url: string): boolean {
        return (
            !isOn(url, this.never) &&
            (this.ofPerson || isAllowedAddress(url, this.hosts))
        );
    }

    /**
     * Pages may load what they need from other hosts, but no tab goes there.
     * Playwright does not stop a redirect before it is followed, so that one
     * is left as soon as it is seen.
     */
    private async refuseOtherHosts(): Promise<void> {
        await this.context.route(
            (url) => !this.mayOpen(url.href),
            (route) =>
                opensInTab(route.request()) ||
                isOn(route.request().url(), this.never)
                    ? // Their page stays as it was, with what they wrote in it.
                      route.abort(this.ofPerson ? 'aborted' : 'blockedbyclient')
                    : route.continue(),
        );
        this.context.on('request', (request) => {
            if (
                request.redirectedFrom() !== null &&
                opensInTab(request) &&
                !this.mayOpen(request.url())
            ) {
                this.wentAway = true;
                void request
                    .frame()
                    .page()
                    .goto('about:blank')
                    .catch(() => undefined);
            }
        });
    }
}

function isOn(address: string, hosts: string[]): boolean {
    const { hostname } = URL.canParse(address)
        ? new URL(address)
        : { hostname: '' };

    return hosts.some(
        (host) => hostname === host || hostname.endsWith(`.${host}`),
    );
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
            isOn(address, hosts))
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
