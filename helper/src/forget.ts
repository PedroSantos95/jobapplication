import type { Browsers } from './browser/browser.ts';
import type { Screenshots } from './browser/screenshots.ts';
import type { Link, LinkStore } from './link.ts';
import type { LinkedInReports } from './linkedin/reports.ts';

/**
 * The web app no longer knows this link: the person removed the computer or
 * deleted the account. Delete what belongs to it: the browser profiles with
 * their sessions, the pictures of pages, the notes and the token.
 *
 * The token goes last. Without it nothing would ask the web app again, so
 * when this returns false the next start tries once more.
 */
export async function forgetAccount(
    store: LinkStore,
    link: Link,
    files: {
        browsers: Pick<Browsers, 'forgetAll'>;
        screenshots: Pick<Screenshots, 'deleteAll'>;
        reports: Pick<LinkedInReports, 'clear'>;
    } | null,
): Promise<boolean> {
    try {
        await files?.browsers.forgetAll();
        await files?.screenshots.deleteAll();
        await files?.reports.clear();
    } catch {
        return false;
    }

    // Unless it was linked again meanwhile, in a terminal.
    if ((await store.read())?.token === link.token) {
        await store.clear();
    }

    return true;
}
