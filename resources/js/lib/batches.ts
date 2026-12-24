import type { TaskAi } from './ai.ts';
import type { HelperTask } from './helperTasks.ts';
import { t } from './i18n.ts';
import type { ListedJob } from './jobs.ts';

/** As `BatchItemState` in PHP. */
export const batchStates = [
    'to_review',
    'writing',
    'waiting',
    'stopped',
    'approved',
    'discarded',
    'cancelled',
    'left_out',
] as const;
export type BatchState = (typeof batchStates)[number];
export type LeftOut = 'closed' | 'has_application';

export type BatchItem = {
    id: number;
    application_id: number | null;
    job_posting_id: number | null;
    job_title: string;
    job_company: string;
    left_out: LeftOut | null;
    state: BatchState;
    /** Put off, or edited and still without a decision. */
    later: boolean;
    /** Only while it waits or after it stopped. */
    task: (Pick<HelperTask, 'id' | 'state' | 'error_code'> & TaskAi) | null;
};

export type BatchCounts = Partial<Record<BatchState, number>>;

export type BatchSummary = {
    id: number;
    created_at: string;
    counts: BatchCounts;
};

/** What the review screen knows about the batch it is going through. */
export type Review = { batch: number; remaining: number };

/**
 * Which of the chosen jobs can be prepared, and why not the others. The web
 * app decides again when it gets the request.
 */
export function splitJobs<
    T extends Pick<ListedJob, 'closed_at' | 'expired' | 'application_id'>,
>(jobs: T[]): { ready: T[]; leftOut: { job: T; reason: LeftOut }[] } {
    const reason = (job: T): LeftOut | null =>
        job.application_id !== null
            ? 'has_application'
            : job.closed_at !== null || job.expired
              ? 'closed'
              : null;

    return {
        ready: jobs.filter((job) => reason(job) === null),
        leftOut: jobs.flatMap((job) => {
            const why = reason(job);

            return why === null ? [] : [{ job, reason: why }];
        }),
    };
}

export function countStates(items: Pick<BatchItem, 'state'>[]): BatchCounts {
    const counts: BatchCounts = {};

    for (const { state } of items) {
        counts[state] = (counts[state] ?? 0) + 1;
    }

    return counts;
}

/** Such as "2 por rever · 1 a escrever". */
export function countsText(counts: BatchCounts): string {
    return batchStates
        .filter((state) => (counts[state] ?? 0) > 0)
        .map((state) => t(`batches.count.${state}`, { count: counts[state]! }))
        .join(' · ');
}

/** Whether something can change without the person doing anything. */
export function isGoing(counts: BatchCounts): boolean {
    return (counts.waiting ?? 0) + (counts.writing ?? 0) > 0;
}

/**
 * What holds the queue: one for each AI that is not ready, because all the
 * tasks for it wait for the same reason.
 */
export function heldBy(
    items: Pick<BatchItem, 'state' | 'task'>[],
): NonNullable<BatchItem['task']>[] {
    const held = items.flatMap(({ state, task }) =>
        state === 'waiting' && task?.waits_for_ai ? [task] : [],
    );

    return held.filter(
        (task, index) =>
            held.findIndex(
                (other) => other.ai_provider === task.ai_provider,
            ) === index,
    );
}
