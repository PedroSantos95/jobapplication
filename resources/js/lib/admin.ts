import { formatMoment } from './dates.ts';
import { t } from './i18n.ts';

export type SwitchChange = { enabled: boolean; by: string | null; at: string };

export type JobFeedProblem =
    | 'unreachable'
    | 'refused'
    | 'not_found'
    | 'rate_limited'
    | 'unreadable'
    | 'changed'
    | 'empty'
    | 'unexpected';

/** A source of shared jobs, with its last run. */
export type JobFeed = {
    enabled: boolean;
    last_change: SwitchChange | null;
    /** Whether the server has its key. */
    configured: boolean;
    running: boolean;
    /** Whether the next run starts as soon as the schedule looks. */
    due: boolean;
    open_jobs: number;
    finished_at: string | null;
    problem: JobFeedProblem | null;
    counts: {
        read: number;
        created: number;
        updated: number;
        closed: number;
        skipped: number;
    } | null;
    next_run_at: string | null;
};

/** Who last moved a switch, and when. */
export function lastChangeText(change: SwitchChange | null): string {
    return change === null
        ? t('admin.never_changed')
        : t(change.enabled ? 'admin.last_on' : 'admin.last_off', {
              name: change.by ?? t('admin.deleted_account'),
              time: formatMoment(change.at),
          });
}

/** How the last run ended. A run with a problem may still have saved jobs. */
export function feedResult({
    problem,
    counts,
}: Pick<JobFeed, 'problem' | 'counts'>): 'complete' | 'partial' | 'failed' {
    if (problem === null) {
        return 'complete';
    }

    return (counts?.read ?? 0) > 0 ? 'partial' : 'failed';
}
