import type { HelperTask } from './helperTasks.ts';

export type LinkedInPauseReason =
    | 'captcha'
    | 'security_check'
    | 'warning'
    | 'signed_out'
    | 'sign_in_page';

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
