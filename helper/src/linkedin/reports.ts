import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import type { HelperApi } from '../api.ts';
import { ForbiddenError, UnlinkedError } from '../api.ts';
import type { LinkedInEvent } from './pages.ts';

/**
 * What the web app still has to be told about LinkedIn. It is kept in a file
 * until it gets through, so that a restart does not forget a pause.
 */
export class LinkedInReports {
    private readonly file: string;

    constructor(folder: string) {
        this.file = join(folder, 'linkedin-reports.json');
    }

    async add(event: LinkedInEvent): Promise<void> {
        await this.save([...(await this.pending()), event]);
    }

    /**
     * Tell the web app what is pending. While this is false, nothing may be
     * done on LinkedIn.
     */
    async deliver(api: HelperApi, signal?: AbortSignal): Promise<boolean> {
        const events = await this.pending();

        while (events.length > 0) {
            try {
                await api.reportLinkedIn(events[0]!, signal);
            } catch (error) {
                if (
                    error instanceof UnlinkedError ||
                    error instanceof ForbiddenError
                ) {
                    throw error;
                }

                // No answer, or LinkedIn is switched off.
                return false;
            }

            events.shift();
            await this.save(events);
        }

        return true;
    }

    /** They are about an account that is no longer linked. */
    async clear(): Promise<void> {
        await this.save([]);
    }

    private async pending(): Promise<LinkedInEvent[]> {
        let text: string;

        try {
            text = await readFile(this.file, 'utf8');
        } catch {
            return [];
        }

        try {
            return JSON.parse(text) as LinkedInEvent[];
        } catch {
            // Something was pending and is no longer known. Stop to be safe.
            return ['warning'];
        }
    }

    private async save(events: LinkedInEvent[]): Promise<void> {
        if (events.length === 0) {
            await rm(this.file, { force: true });

            return;
        }

        await mkdir(dirname(this.file), { recursive: true });
        await writeFile(this.file, JSON.stringify(events));
    }
}
