/**
 * Stands in for the `claude` program. The first argument says how to behave,
 * the second where to write down what it was given.
 */
import { appendFileSync, readdirSync } from 'node:fs';

const [mode, record, ...args] = process.argv.slice(2);

function result(fields: object, code = 0): void {
    console.log(
        JSON.stringify({ type: 'result', subtype: 'success', ...fields }),
    );
    process.exitCode = code;
}

const input: Buffer[] = [];

if (args[0] !== 'auth') {
    for await (const chunk of process.stdin) {
        input.push(chunk as Buffer);
    }
}

if (record) {
    appendFileSync(
        record,
        `${JSON.stringify({
            pid: process.pid,
            args,
            cwd: process.cwd(),
            files: readdirSync('.'),
            input: Buffer.concat(input).toString('utf8'),
            env: Object.keys(process.env).filter((name) =>
                /^(ANTHROPIC|CLAUDE)/i.test(name),
            ),
        })}\n`,
    );
}

if (args[0] === 'auth') {
    const loggedIn = mode !== 'signed-out';
    console.log(JSON.stringify({ loggedIn, email: 'ana@example.com' }));
    process.exitCode = loggedIn ? 0 : 1;
} else {
    switch (mode) {
        case 'good':
            result({
                is_error: false,
                result: 'x',
                structured_output: { answer: 'Tudo pronto.' },
                modelUsage: {
                    'claude-pequeno': { outputTokens: 9 },
                    'claude-principal': { outputTokens: 80 },
                },
            });
            break;
        case 'wrong-shape':
            result({ is_error: false, structured_output: { other: 1 } });
            break;
        case 'no-shape':
            result({ is_error: false, result: "You've hit your stride." });
            break;
        case 'gave-up':
            result(
                {
                    subtype: 'error_max_structured_output_retries',
                    is_error: true,
                    errors: ['x'],
                },
                1,
            );
            break;
        case 'limit':
            result(
                {
                    is_error: true,
                    api_error_status: 429,
                    result: "You've hit your session limit · resets 3pm",
                },
                1,
            );
            break;
        case 'signed-out':
            // As Claude Code 2.1.356 answers without a sign-in.
            result(
                {
                    is_error: true,
                    api_error_status: null,
                    api_error: 'no_credential',
                    result: 'Not logged in · Please run /login',
                },
                1,
            );
            break;
        case 'expired':
            result(
                { is_error: true, result: 'Login expired · Please run /login' },
                1,
            );
            break;
        case 'busy':
            result(
                {
                    is_error: true,
                    api_error_status: 429,
                    result: 'Server is temporarily limiting requests (not your usage limit)',
                },
                1,
            );
            break;
        case 'old':
            console.error("error: unknown option '--safe-mode'");
            process.exitCode = 1;
            break;
        case 'garbage':
            console.log('not json');
            break;
        case 'hang':
            setInterval(() => undefined, 1000);
            break;
    }
}
