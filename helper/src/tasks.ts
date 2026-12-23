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
    assess_fit: {
        // As JSON, so no advert can pass for the end of another.
        1: ({ instructions, jobs, profile }) => ({
            instructions: String(instructions),
            data: {
                jobs: JSON.stringify(jobs, null, 1),
                profile: JSON.stringify(profile, null, 1),
            },
        }),
    },
    read_cv: {
        1: ({ instructions, cv }) => ({
            instructions: String(instructions),
            data: { cv: String(cv) },
        }),
    },
    tailor_application: {
        1: tailorApplication,
        // Adds the version to start from, when the person asked for a change.
        2: (input) => {
            const { instructions, data } = tailorApplication(input);
            const previous = input['previous'];

            return {
                instructions,
                data:
                    previous === undefined
                        ? data
                        : { ...data, previous: asText(previous) },
            };
        },
    },
};

/** The contact stays out: the web app writes it into the documents. */
function tailorApplication(input: Record<string, unknown>): Prompt {
    return {
        instructions: String(input['instructions']),
        data: {
            job: advert(input['job'] as Record<string, string>),
            profile: JSON.stringify(input['profile'], null, 1),
        },
    };
}

function asText(previous: unknown): string {
    return Object.entries(previous as Record<string, string>)
        .map(([name, text]) => `# ${name}\n\n${text}`)
        .join('\n\n');
}

function advert({ title, company, description }: Record<string, string>) {
    return `${title}\n${company}\n\n${description}`;
}

export function knownVersions(
    tasks: Record<string, Record<number, unknown>> = aiTasks,
): Record<string, number[]> {
    return Object.fromEntries(
        Object.entries(tasks).map(([type, versions]) => [
            type,
            Object.keys(versions).map(Number),
        ]),
    );
}
