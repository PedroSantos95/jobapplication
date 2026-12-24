import { mkdir, readdir, rm, stat } from 'node:fs/promises';
import { join } from 'node:path';
import type { Page } from 'playwright-core';

const KEEP_MS = 3 * 24 * 60 * 60_000;

/**
 * Pictures of pages where a task stopped, so the person can see why. They
 * stay on this computer, in the private folder, for three days.
 */
export class Screenshots {
    private readonly folder: string;

    constructor(folder: string) {
        this.folder = join(folder, 'screenshots');
    }

    /** Never of a page that asks for a password. Never fails. */
    async take(page: Page, code: string): Promise<void> {
        try {
            if ((await page.locator('input[type=password]').count()) > 0) {
                return;
            }

            await mkdir(this.folder, { recursive: true });
            const time = new Date().toISOString().replace(/[:.]/g, '-');
            await page.screenshot({
                path: join(this.folder, `${time}-${code}.png`),
                timeout: 5_000,
            });
        } catch {
            // The window may already be closed.
        }
    }

    async deleteAll(): Promise<void> {
        await rm(this.folder, { recursive: true, force: true });
    }

    async deleteOld(now = Date.now()): Promise<void> {
        const names = await readdir(this.folder).catch(() => []);

        for (const name of names) {
            const path = join(this.folder, name);

            try {
                if (now - (await stat(path)).mtimeMs >= KEEP_MS) {
                    await rm(path);
                }
            } catch {
                // Open in another program. The next time gets it.
            }
        }
    }
}
