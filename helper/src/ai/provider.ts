import type { Prompt } from './prompt.ts';

/** Also the codes the web app has a text for. */
export type AiErrorCode =
    | 'ai_limit'
    | 'ai_signed_out'
    | 'ai_missing'
    | 'ai_timeout'
    | 'ai_error'
    | 'invalid_result';

/** Never carries what the AI said, which could quote personal data. */
export class AiError extends Error {
    readonly code: AiErrorCode;

    /** After a limit, when the AI said until when. */
    readonly resumesInMs: number | null;

    constructor(code: AiErrorCode, resumesInMs: number | null = null) {
        super(`The AI stopped with ${code}.`);
        this.code = code;
        this.resumesInMs = resumesInMs;
    }
}

export type AiStatus = 'ready' | 'missing' | 'signed_out';

export type AiAnswer = {
    /** Fits the schema that was asked for. */
    result: unknown;

    /** Which AI answered. */
    provider: AiName;
    model: string | null;
};

export type AiName = 'claude' | 'codex';

/** For the texts. The name of the program, and of the plan it uses. */
export const aiPrograms: Record<
    AiName,
    { ai: string; plan: string; command: string; install: string }
> = {
    claude: {
        ai: 'Claude Code',
        plan: 'Claude',
        command: 'claude auth login',
        install: 'https://code.claude.com/docs/en/setup',
    },
    codex: {
        ai: 'Codex',
        plan: 'ChatGPT',
        command: 'codex login',
        install: 'https://developers.openai.com/codex',
    },
};

/**
 * An AI program the person has installed and signed in to. The helper runs it
 * as it is and never sees its credentials.
 */
export interface AiProvider {
    /** As the web app calls it. */
    readonly name: AiName;

    status(): Promise<AiStatus>;

    /** Start the program's own sign-in, in this terminal. */
    signIn(): Promise<void>;

    /**
     * Answer a prompt with an object that fits the schema. Rejects with an
     * AiError, or with the reason of the signal once the program has ended.
     */
    run(
        prompt: Prompt,
        schema: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<AiAnswer>;
}
