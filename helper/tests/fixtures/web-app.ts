import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import type { TestContext } from 'node:test';
import type { Task } from '../../src/api.ts';
import { defaultTiming } from '../../src/worker.ts';

type Request = { path: string; body: Record<string, unknown>; token: string };
type Answer = {
    status: number;
    body?: object;
    headers?: Record<string, string>;
};

export const TOKEN = 'token-falso';
export const timing = {
    ...defaultTiming,
    pollMinMs: 20,
    pollMaxMs: 60,
    pauseMs: { ...defaultTiming.pauseMs, ai_error: 0 },
    browserPauseMs: 0,
};

/** The API of the web app, reduced to what `contracts/README.md` says. */
export async function fakeWebApp(context: TestContext, queued: Task[] = []) {
    const requests: Request[] = [];
    const versions: unknown[] = [];
    const answers: Record<string, () => Answer> = {
        next: () => ({ status: 200, body: { task: queued.shift() ?? null } }),
        renew: () => ({ status: 200, body: { lease_seconds: 1 } }),
        part: () => ({ status: 200, body: { state: 'running' } }),
        result: () => ({ status: 200, body: { state: 'succeeded' } }),
        stop: () => ({ status: 200, body: { state: 'queued' } }),
        link: () => ({ status: 201, body: { token: TOKEN } }),
        report: () => ({ status: 200, body: { paused: true } }),
        submission: () => ({ status: 200, body: { lease_seconds: 60 } }),
    };
    const server = createServer((request, response) => {
        const chunks: Buffer[] = [];
        request.on('data', (chunk: Buffer) => chunks.push(chunk));
        request.on('end', () => {
            const path = request.url ?? '';
            versions.push(request.headers['x-helper-version']);
            requests.push({
                path,
                body: JSON.parse(
                    Buffer.concat(chunks).toString('utf8'),
                ) as Record<string, unknown>,
                token: request.headers.authorization ?? '',
            });
            const answer = answers[path.split('/').at(-1) ?? '']!();
            response.writeHead(answer.status, {
                'Content-Type': 'application/json',
                ...answer.headers,
            });
            response.end(JSON.stringify(answer.body ?? {}));
        });
    });
    await new Promise<void>((resolve) =>
        server.listen(0, '127.0.0.1', resolve),
    );
    context.after(() => {
        server.closeAllConnections();
        server.close();
    });

    return {
        address: `http://127.0.0.1:${(server.address() as AddressInfo).port}`,
        answers,
        requests,
        /** The version of the helper in each request. */
        versions,
        of: (action: string) =>
            requests.filter(({ path }) => path.endsWith(`/${action}`)),
    };
}
