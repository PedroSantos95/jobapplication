import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';

export type LinkedInPauseReason =
    | 'captcha'
    | 'security_check'
    | 'warning'
    | 'signed_out'
    | 'sign_in_page'
    | 'unconfirmed';

export type LinkedInLimit = {
    use: 'search' | 'application';
    per_day: number;
    max: number;
    used: number;
};

/** The newest task that connects or disconnects. */
export type LinkedInTask = Pick<HelperTask, 'state' | 'error_code'> & {
    type: 'linkedin_connect' | 'linkedin_disconnect';
};

/** What the page says about that task, or null when there is nothing to say. */
export function taskMessage(
    task: LinkedInTask | null,
):
    | 'linkedin.waiting'
    | 'linkedin.connecting'
    | 'linkedin.disconnecting'
    | null {
    if (task?.state === 'queued') {
        return 'linkedin.waiting';
    }

    if (task?.state !== 'running') {
        return null;
    }

    return task.type === 'linkedin_connect'
        ? 'linkedin.connecting'
        : 'linkedin.disconnecting';
}

/** Why the last attempt stopped, when the person can still do something. */
export function taskProblem(task: LinkedInTask | null): string | null {
    return task?.state === 'failed' || task?.state === 'waiting_for_user'
        ? task.error_code
        : null;
}

export type LinkedInSearch = {
    id: number;
    keywords: string;
    location: string | null;
    remote: boolean;
    posted_within: 'day' | 'week' | 'month' | null;
    ran_at: string | null;
    has_more: boolean;
    counts: { created: number; updated: number; skipped: number };

    /** The last run. */
    task: Pick<HelperTask, 'state' | 'error_code'> | null;
};

export const postedWithin = (['any', 'day', 'week', 'month'] as const).map(
    (value) => ({ value, label: t(`linkedin_search.posted.${value}`) }),
);

/** What a search looks for besides its keywords. */
export function describeSearch(
    search: Pick<LinkedInSearch, 'location' | 'remote' | 'posted_within'>,
): string {
    return [
        search.location,
        search.remote && t('linkedin_search.remote'),
        t(`linkedin_search.posted.${search.posted_within ?? 'any'}`),
    ]
        .filter(Boolean)
        .join(' · ');
}

export function searchMessage(
    search: LinkedInSearch,
):
    | 'linkedin_search.waiting'
    | 'linkedin_search.running'
    | 'linkedin_search.nothing_found'
    | null {
    switch (search.task?.state) {
        case 'queued':
            return 'linkedin_search.waiting';
        case 'running':
            return 'linkedin_search.running';
        case 'succeeded':
            return total(search) === 0 ? 'linkedin_search.nothing_found' : null;
        default:
            return null;
    }
}

/** How many jobs the last run found, also when it was cut short. */
export function foundText(search: LinkedInSearch): string {
    return total(search) === 0 ? '' : t('linkedin_search.found', search.counts);
}

function total({ counts }: LinkedInSearch): number {
    return counts.created + counts.updated + counts.skipped;
}
