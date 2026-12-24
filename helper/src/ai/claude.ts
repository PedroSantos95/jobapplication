import { existsSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { runProgram } from '../process.ts';
import type { Command, Outcome } from '../process.ts';
import { timeToReset } from './limit.ts';
import {
    environmentWithout,
    inEmptyFolder,
    parseJson,
    pathFolders,
    RUN_TIMEOUT_MS,
    STATUS_TIMEOUT_MS,
} from './programs.ts';
import { AiError } from './provider.ts';
import type { AiAnswer, AiProvider, AiStatus } from './provider.ts';
import { buildPrompt, SYSTEM_PROMPT } from './prompt.ts';
import type { Prompt } from './prompt.ts';

/**
 * Print mode with nothing of the person's setup: no tools, settings, hooks,
 * memory, skills or MCP servers, and nothing saved.
 */
const RUN_ARGS = [
    '-p',
    '--output-format',
    'json',
    '--tools',
    '',
    '--safe-mode',
    '--setting-sources',
    '',
    '--strict-mcp-config',
    '--disable-slash-commands',
    '--no-session-persistence',
    '--permission-mode',
    'dontAsk',
    '--system-prompt',
    SYSTEM_PROMPT,
];

/** The parts of the JSON that `claude -p` prints which are used here. */
type Envelope = {
    is_error?: boolean;
    subtype?: string;
    result?: string;
    errors?: string[];
    api_error?: string | null;
    api_error_status?: number | null;
    structured_output?: unknown;
    modelUsage?: Record<string, { outputTokens?: number }>;
};

/** The unmodified Claude Code on this computer, with the person's own plan. */
export class ClaudeCode implements AiProvider {
    readonly name = 'claude';
    private readonly find: () => Command | null;
    private readonly timeoutMs: number;

    constructor(
        find: () => Command | null = findClaude,
        timeoutMs = RUN_TIMEOUT_MS,
    ) {
        this.find = find;
        this.timeoutMs = timeoutMs;
    }

    async status(): Promise<AiStatus> {
        const command = this.find();

        if (command === null) {
            return 'missing';
        }

        const outcome = await inEmptyFolder((cwd) =>
            runProgram(command, ['auth', 'status'], {
                cwd,
                env: claudeEnvironment(),
                timeoutMs: STATUS_TIMEOUT_MS,
            }),
        );

        if (outcome.end === 'not_started') {
            return 'missing';
        }

        // The answer also has the person's email. Only this field is used.
        return parseJson<{ loggedIn?: boolean }>(outcome.stdout)?.loggedIn ===
            true
            ? 'ready'
            : 'signed_out';
    }

    async signIn(): Promise<void> {
        const command = this.find();

        if (command !== null) {
            await runProgram(command, ['auth', 'login'], {
                cwd: homedir(),
                env: claudeEnvironment(),
                inTerminal: true,
            });
        }
    }

    async run(
        prompt: Prompt,
        schema: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<AiAnswer> {
        const command = this.find();

        if (command === null) {
            throw new AiError('ai_missing');
        }

        // Claude Code does not know our schema names.
        const { $schema: _, $id: __, ...shape } = schema;

        const outcome = await inEmptyFolder((cwd) =>
            runProgram(
                command,
                [...RUN_ARGS, '--json-schema', JSON.stringify(shape)],
                {
                    cwd,
                    env: claudeEnvironment(),
                    // Not an argument: other programs can see those.
                    input: buildPrompt(prompt),
                    signal,
                    timeoutMs: this.timeoutMs,
                },
            ),
        );

        signal.throwIfAborted();

        return readResult(outcome);
    }
}

function readResult(outcome: Outcome): AiAnswer {
    if (outcome.end === 'timeout') {
        throw new AiError('ai_timeout');
    }

    if (outcome.end === 'not_started') {
        throw new AiError('ai_missing');
    }

    const envelope = parseJson<Envelope>(outcome.stdout);

    if (envelope === null) {
        // An older version does not know all the options.
        throw new AiError(
            outcome.stderr.includes('unknown option')
                ? 'ai_missing'
                : 'ai_error',
        );
    }

    if (envelope.subtype === 'error_max_structured_output_retries') {
        throw new AiError('invalid_result');
    }

    if (envelope.is_error || outcome.code !== 0) {
        throw problem(envelope);
    }

    if (envelope.structured_output === undefined) {
        throw new AiError('invalid_result');
    }

    return {
        result: envelope.structured_output,
        provider: 'claude',
        model: mainModel(envelope),
    };
}

/** Claude Code may use a small model on the side. The main one writes most. */
function mainModel({ modelUsage = {} }: Envelope): string | null {
    const [main] = Object.entries(modelUsage).sort(
        ([, a], [, b]) => (b.outputTokens ?? 0) - (a.outputTokens ?? 0),
    );

    return main?.[0] ?? null;
}

function problem(envelope: Envelope): AiError {
    const text = [envelope.result, ...(envelope.errors ?? [])].join('\n');

    if (
        envelope.api_error === 'no_credential' ||
        envelope.api_error_status === 401 ||
        /not logged in|login expired|login reached its time limit|session has expired|sign in again|oauth token|run \/login/i.test(
            text,
        )
    ) {
        return new AiError('ai_signed_out');
    }

    // A busy server also answers 429, so the status alone does not tell.
    if (
        /(hit|reached) your .*limit|usage limit reached|out of (extra )?usage|credit balance is too low/i.test(
            text,
        )
    ) {
        return new AiError('ai_limit', timeToReset(text));
    }

    return new AiError('ai_error');
}

/**
 * The environment without anything that changes Claude Code or replaces the
 * person's own sign-in, such as an API key that would be billed apart.
 */
export function claudeEnvironment(
    env: NodeJS.ProcessEnv = process.env,
): NodeJS.ProcessEnv {
    return environmentWithout(
        /^(ANTHROPIC|CLAUDE)/i,
        ['CLAUDE_CONFIG_DIR', 'CLAUDE_CODE_GIT_BASH_PATH'],
        env,
    );
}

/**
 * Where Claude Code is: on the PATH, where its installer puts it, or behind
 * the script that npm creates, which cannot be started without a shell.
 */
export function findClaude(
    env: NodeJS.ProcessEnv = process.env,
    home = homedir(),
    windows = process.platform === 'win32',
): Command | null {
    const name = windows ? 'claude.exe' : 'claude';
    const folders = pathFolders(env);
    const file = [
        ...folders.map((folder) => join(folder, name)),
        join(home, '.local', 'bin', name),
        ...folders.map((folder) =>
            join(
                folder,
                'node_modules',
                '@anthropic-ai',
                'claude-code',
                'bin',
                'claude.exe',
            ),
        ),
    ].find((candidate) => existsSync(candidate));

    return file === undefined ? null : { file, args: [] };
}
