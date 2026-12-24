import { existsSync } from 'node:fs';
import { mkdir, writeFile } from 'node:fs/promises';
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
import { buildPrompt, SYSTEM_PROMPT } from './prompt.ts';
import type { Prompt } from './prompt.ts';
import { AiError } from './provider.ts';
import type { AiAnswer, AiProvider, AiStatus } from './provider.ts';

/**
 * Everything that gives Codex a tool or more to read. A read-only sandbox
 * still lets commands read the files of the person, so there are no commands.
 * A version that does not know one of these names only prints a warning.
 */
const FEATURES_OFF = [
    'shell_tool',
    'unified_exec',
    'shell_snapshot',
    'view_image',
    'image_generation',
    'apps',
    'plugins',
    'remote_plugin',
    'tool_suggest',
    'hooks',
    'memories',
    'multi_agent',
    'goals',
    'sleep_tool',
    'browser_use',
    'browser_use_external',
    'in_app_browser',
    'computer_use',
    'default_mode_request_user_input',
];

/**
 * Never add `forced_login_method`: when it does not match, Codex signs the
 * person out. Nor `cli_auth_credentials_store`, which could move the sign-in.
 */
const SETTINGS = [
    'approval_policy="never"',
    'web_search="disabled"',
    'project_doc_max_bytes=0',
    'skills.include_instructions=false',
    'analytics.enabled=false',
    ...FEATURES_OFF.map((name) => `features.${name}=false`),
    // A JSON string is also a TOML string.
    `developer_instructions=${JSON.stringify(SYSTEM_PROMPT)}`,
];

/**
 * Not `--json`: those events do not say which model answered. Without it the
 * answer goes to stdout, and the model and the errors to stderr.
 */
const RUN_ARGS = [
    'exec',
    '--sandbox',
    'read-only',
    '--skip-git-repo-check',
    '--ephemeral',
    '--ignore-user-config',
    '--ignore-rules',
    '--color',
    'never',
    ...SETTINGS.flatMap((setting) => ['-c', setting]),
];

/** The unmodified Codex on this computer, with the person's ChatGPT plan. */
export class Codex implements AiProvider {
    readonly name = 'codex';
    private readonly find: () => Command | null;
    private readonly timeoutMs: number;

    constructor(
        find: () => Command | null = findCodex,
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
            runProgram(command, ['login', 'status'], {
                cwd,
                env: codexEnvironment(),
                timeoutMs: STATUS_TIMEOUT_MS,
            }),
        );

        if (outcome.end === 'not_started') {
            return 'missing';
        }

        // An API key is also a sign-in, but it is billed apart from the plan.
        return outcome.code === 0 &&
            /^Logged in using ChatGPT\s*$/m.test(
                `${outcome.stdout}\n${outcome.stderr}`,
            )
            ? 'ready'
            : 'signed_out';
    }

    async signIn(): Promise<void> {
        const command = this.find();

        if (command !== null) {
            await runProgram(command, ['login'], {
                cwd: homedir(),
                env: codexEnvironment(),
                inTerminal: true,
            });
        }
    }

    async run(
        prompt: Prompt,
        schema: Record<string, unknown>,
        signal: AbortSignal,
    ): Promise<AiAnswer> {
        // Codex would use an API key without a word.
        const status = await this.status();
        signal.throwIfAborted();

        const command = this.find();

        if (command === null || status === 'missing') {
            throw new AiError('ai_missing');
        }

        if (status === 'signed_out') {
            throw new AiError('ai_signed_out');
        }

        const input = buildPrompt(prompt);
        const outcome = await inEmptyFolder(async (folder) => {
            const cwd = join(folder, 'work');
            const shape = join(folder, 'schema.json');
            await mkdir(cwd);
            await writeFile(shape, JSON.stringify(strictSchema(schema)));

            return runProgram(
                command,
                // The dash reads the prompt from the standard input: other
                // programs can see the arguments.
                [...RUN_ARGS, '--output-schema', shape, '-'],
                {
                    cwd,
                    env: codexEnvironment(),
                    input,
                    signal,
                    timeoutMs: this.timeoutMs,
                },
            );
        });

        signal.throwIfAborted();

        return readResult(outcome, input);
    }
}

function readResult(outcome: Outcome, input: string): AiAnswer {
    if (outcome.end === 'timeout') {
        throw new AiError('ai_timeout');
    }

    if (outcome.end === 'not_started') {
        throw new AiError('ai_missing');
    }

    // Codex repeats the prompt, where an advert could pose as Codex.
    const said = outcome.stderr
        .replaceAll('\r\n', '\n')
        .split(input.replaceAll('\r\n', '\n'))
        .join('');

    if (outcome.code !== 0) {
        throw problem(said);
    }

    const result = parseJson(outcome.stdout);

    if (result === null) {
        throw new AiError('invalid_result');
    }

    return { result, provider: 'codex', model: usedModel(said) };
}

/** From the summary at the start, unless OpenAI changed it on the way. */
function usedModel(said: string): string | null {
    const [, summary = '', rest = ''] =
        /^-{8}\n([\s\S]*?)\n-{8}$([\s\S]*)/m.exec(said) ?? [];
    const model =
        [...rest.matchAll(/^model rerouted: \S+ -> (\S+)/gm)].at(-1)?.[1] ??
        /^model: (\S+)$/m.exec(summary)?.[1];

    // The web app refuses a result with any other name.
    return model !== undefined && /^[\w.:@/[\]-]{1,100}$/.test(model)
        ? model
        : null;
}

function problem(said: string): AiError {
    // Each retry also prints one. The last is the reason it gave up.
    const text = said.slice(
        Math.max(0, ...[...said.matchAll(/^error: /gim)].map((m) => m.index)),
    );

    if (
        /unexpected argument|unrecognized subcommand|invalid value|error loading config|unknown (field|variant)|newer version of codex/i.test(
            text,
        )
    ) {
        return new AiError('ai_missing');
    }

    if (
        /not logged in|sign(ing)? in again|log(ging)? in again|401 unauthorized/i.test(
            text,
        )
    ) {
        return new AiError('ai_signed_out');
    }

    // A busy server also speaks of a rate limit, which is not the plan's.
    if (
        /(hit|reached) your .*(limit|cap)\b|usage limit|out of credits|quota exceeded|upgrade to plus/i.test(
            text,
        )
    ) {
        return new AiError('ai_limit', timeToReset(text));
    }

    return new AiError('ai_error');
}

/**
 * The schema as OpenAI accepts it: without our names, and with a type next to
 * each list of values. A test checks that the contracts fit the other rules.
 */
export function strictSchema(
    schema: Record<string, unknown>,
): Record<string, unknown> {
    const { $schema: _, $id: __, ...shape } = schema;

    return withTypes(shape) as Record<string, unknown>;
}

function withTypes(node: unknown): unknown {
    if (Array.isArray(node)) {
        return node.map(withTypes);
    }

    if (typeof node !== 'object' || node === null) {
        return node;
    }

    const typed = Object.fromEntries(
        Object.entries(node).map(([key, value]) => [
            key,
            key === 'enum' ? value : withTypes(value),
        ]),
    );
    const values = typed['enum'];

    // A property may itself be called "enum": then it is not a list.
    if (!Array.isArray(values) || 'type' in typed) {
        return typed;
    }

    const types = [
        ...new Set(
            values.map((value) => (value === null ? 'null' : typeof value)),
        ),
    ];

    return { type: types.length === 1 ? types[0] : types, ...typed };
}

/**
 * The environment without anything that changes Codex or replaces the person's
 * own sign-in, such as an API key that would be billed apart.
 */
export function codexEnvironment(
    env: NodeJS.ProcessEnv = process.env,
): NodeJS.ProcessEnv {
    return environmentWithout(
        /^(CODEX|OPENAI)/i,
        ['CODEX_HOME', 'CODEX_CA_CERTIFICATE'],
        env,
    );
}

/**
 * Where Codex is: on the PATH, where its installer puts it, or behind the
 * script that npm creates, which cannot be started without a shell.
 */
export function findCodex(
    env: NodeJS.ProcessEnv = process.env,
    home = homedir(),
    windows = process.platform === 'win32',
    arch: string = process.arch,
): Command | null {
    const name = windows ? 'codex.exe' : 'codex';
    const folders = pathFolders(env);
    const [cpu, target] =
        arch === 'arm64'
            ? ['arm64', 'aarch64-pc-windows-msvc']
            : ['x64', 'x86_64-pc-windows-msvc'];
    const inPackage = [
        '@openai',
        `codex-win32-${cpu}`,
        'vendor',
        target,
        'bin',
        'codex.exe',
    ];
    const file = [
        ...folders.map((folder) => join(folder, name)),
        join(
            env['LOCALAPPDATA'] ?? join(home, 'AppData', 'Local'),
            'Programs',
            'OpenAI',
            'Codex',
            'bin',
            name,
        ),
        ...folders.flatMap((folder) => {
            const modules = join(folder, 'node_modules');

            return [
                join(modules, '@openai', 'codex', 'node_modules', ...inPackage),
                join(modules, ...inPackage),
            ];
        }),
    ].find((candidate) => existsSync(candidate));

    return file === undefined ? null : { file, args: [] };
}
