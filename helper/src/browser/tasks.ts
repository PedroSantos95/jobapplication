import type { Page } from 'playwright-core';
import { formTasks } from '../forms/tasks.ts';
import { linkedInTasks } from '../linkedin/tasks.ts';
import type { Browsers, BrowserWindow, Profile } from './browser.ts';

/** What a browser task can use while it runs. */
export type BrowserWork = {
    signal: AbortSignal;

    /** Open the window of the task. It closes by itself when the task ends. */
    open: () => Promise<BrowserWindow>;

    /** Delete the profile of the task, with its sessions. */
    forget: () => Promise<void>;

    /** Send a piece of the result that stays whatever becomes of the task. */
    keep: (part: Record<string, unknown>) => Promise<void>;

    /**
     * Call it right before submitting anything, and submit only if it
     * resolves. From then on the task is never repeated by itself.
     */
    beforeSubmitting: () => Promise<void>;

    /**
     * Leave the window open for the person once the web app has the result.
     * Its profile is not used by another task until they close it.
     */
    leaveOpen: () => void;
};

export type BrowserTask = {
    profile: Profile;

    /** The hosts its window may open, with their subdomains. */
    hosts: (input: Record<string, unknown>) => string[];

    /** Hosts its window asks nothing of, not even when the person has it. */
    never?: string[];

    /** Runs only while the web app says LinkedIn is on. */
    linkedIn?: boolean;

    /** The person signs in during the task, so no pictures are taken. */
    signIn?: boolean;

    /** Returns a result that fits the schema of the task. */
    run: (
        input: Record<string, unknown>,
        work: BrowserWork,
    ) => Promise<Record<string, unknown>>;
};

/** By type and version. */
export type BrowserTasks = Record<string, Record<number, BrowserTask>>;

export const browserTasks: BrowserTasks = {
    ...linkedInTasks(),
    ...formTasks(),
};

/** Everything the worker needs to run browser tasks. */
export type BrowserTools = {
    browsers: Browsers;
    tasks: BrowserTasks;
    screenshots: {
        take: (page: Page, code: string) => Promise<void>;
        deleteOld: () => Promise<void>;
        deleteAll: () => Promise<void>;
    };
};
