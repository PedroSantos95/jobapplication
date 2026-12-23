import type { Prompt } from './ai/prompt.ts';

/** How to ask the AI for one version of a task type. */
export type AiTask = (input: Record<string, unknown>) => Prompt;

/**
 * The AI tasks this helper knows, by type and version. Text that came from
 * outside, such as a job advert, always goes in `data`.
 */
export const aiTasks: Record<string, Record<number, AiTask>> = {
    ai_check: {
        1: (input) => ({ instructions: String(input['prompt']) }),
    },
};

export function knownVersions(tasks = aiTasks): Record<string, number[]> {
    return Object.fromEntries(
        Object.entries(tasks).map(([type, versions]) => [
            type,
            Object.keys(versions).map(Number),
        ]),
    );
}
