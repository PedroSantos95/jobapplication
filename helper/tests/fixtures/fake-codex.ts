/**
 * Stands in for the `codex` program, as its source describes version 0.180.0.
 * The first argument says how to behave, the second where to write down what
 * it was given.
 */
import { appendFileSync, readdirSync, readFileSync } from 'node:fs';

const [mode, record, ...args] = process.argv.slice(2);
const login = args[0] === 'login';
const input: Buffer[] = [];

if (!login) {
    for await (const chunk of process.stdin) {
        input.push(chunk as Buffer);
    }
}

const prompt = Buffer.concat(input).toString('utf8');
const schema = args[args.indexOf('--output-schema') + 1];

if (record) {
    appendFileSync(
        record,
        `${JSON.stringify({
            pid: process.pid,
            args,
            cwd: process.cwd(),
            files: readdirSync('.'),
            input: prompt,
            env: Object.keys(process.env).filter((name) =>
                /^(CODEX|OPENAI)/i.test(name),
            ),
            schema: login ? null : readFileSync(schema!, 'utf8'),
        })}\n`,
    );
}

/** The summary and the prompt, which come before anything else. */
function begin(): void {
    console.error(
        [
            'OpenAI Codex v0.180.0',
            '--------',
            `workdir: ${process.cwd()}`,
            'model: gpt-falso',
            'provider: openai',
            'approval: never',
            'sandbox: read-only',
            '--------',
            `user\n${prompt}`,
        ].join('\n'),
    );
}

function answer(text: string): void {
    begin();
    console.error(`codex\n${text}\ntokens used\n1,234`);
    console.log(text);
}

function fail(...errors: string[]): void {
    begin();
    errors.forEach((error) => console.error(`ERROR: ${error}`));
    process.exitCode = 1;
}

if (login) {
    const [text, code] =
        mode === 'signed-out'
            ? ['Not logged in', 1]
            : mode === 'api-key'
              ? ['API key configured - sk-falso***falsa', 0]
              : ['Logged in using ChatGPT', 0];
    console.error(text);
    process.exitCode = Number(code);
} else {
    switch (mode) {
        case 'good':
            answer('{"answer":"Tudo pronto."}');
            break;
        case 'rerouted':
            begin();
            console.error('model rerouted: gpt-falso -> gpt-outro');
            console.log('{"answer":"Tudo pronto."}');
            break;
        case 'wrong-shape':
            answer('{"other":1}');
            break;
        case 'no-shape':
            answer("You've hit your stride.");
            break;
        case 'limit':
            fail(
                'You’ve hit your usage limit. Upgrade to Pro or try again at 3:00 PM.',
            );
            break;
        case 'credits':
            fail('Your workspace is out of credits. Add credits to continue.');
            break;
        case 'expired':
            fail(
                'Your access token could not be refreshed. Please log out and sign in again.',
            );
            break;
        case 'busy':
            fail(
                'Reconnecting... 1/5',
                'rate limit exceeded: Selected model is at capacity.',
            );
            break;
        case 'old':
            console.error(
                "error: unexpected argument '--ignore-user-config' found",
            );
            process.exitCode = 2;
            break;
        case 'hang':
            begin();
            setInterval(() => undefined, 1000);
            break;
    }
}
