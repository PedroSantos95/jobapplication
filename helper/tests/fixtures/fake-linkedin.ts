import { existsSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import type { LinkedInSite } from '../../src/linkedin/tasks.ts';
import {
    changedPage,
    emptyPage,
    jobPage,
    resultsPage,
} from './linkedin-pages.ts';
import type { JobPage } from './linkedin-pages.ts';
import { applyPage } from './linkedin-forms.ts';
import type { ApplyPage, SentForm } from './linkedin-forms.ts';

export const PASSWORD = 'palavra-passe-sintetica';
export const COOKIE = 'cookie-sintetico';

const page = (title: string, body: string) =>
    `<!doctype html><html lang="pt"><meta charset="utf-8"><title>${title}</title><body style="font:16px system-ui;max-width:40rem;margin:4rem auto"><p>Página de teste que imita o LinkedIn.</p><h1>${title}</h1>${body}</body></html>`;

/** When a late challenge appears: after the short waits of its tests. */
const LATE_MS = 1_200;

/**
 * For late challenges: a page may keep changing for much longer than they
 * take, so the result does not depend on the speed of the computer.
 */
export const slowly = { settleMs: 30_000, settleMaxMs: 60_000 };

const challenge =
    '<iframe src="/captcha-frame" width="300" height="200"></iframe>';

const pages: Record<string, string> = {
    '/login': page(
        'Iniciar sessão',
        '<form method="post" action="/checkpoint/lg/login-submit"><p><input name="session_key" aria-label="Email"></p><p><input name="session_password" type="password" aria-label="Palavra-passe"></p><button>Entrar</button></form>',
    ),
    '/feed/': page(
        'Início',
        '<iframe src="/recaptcha/anchor?size=invisible"></iframe>',
    ),
    '/jobs/': page('Ofertas', '<h2>Automation engineer</h2>'),
    '/authwall': page('Junte-se ao LinkedIn', ''),
    '/checkpoint/challenge/1': page('Verificação de segurança', ''),
    '/captcha': page('Só mais um passo', challenge),
    // Complete at first, and then a script draws the challenge.
    '/captcha/late': page(
        'Um momento',
        `<script>setTimeout(() => document.body.insertAdjacentHTML('beforeend', '${challenge}'), ${LATE_MS})</script>`,
    ),
    '/captcha/never': page('Um momento', ''),
    // Goes from page to page for a while, and only then to the challenge.
    '/captcha/moving': page(
        'Um momento',
        `<script>const first = Number(location.hash.slice(1)) || Date.now(); if (Date.now() - first > ${LATE_MS}) location.replace('/captcha'); else location.replace('/captcha/moving?' + Math.random() + '#' + first)</script>`,
    ),
    '/restricted': page('Your account has been restricted', ''),
    '/aviso': page('Detetámos atividade invulgar na sua conta', ''),
};

/**
 * A local site that imitates the pages of LinkedIn the helper has to know.
 * `show` makes the home page go to another one. `results` has the jobs of each
 * page of a search, and `jobs` what the page of a job shows.
 */
export async function startFakeLinkedIn(port = 0) {
    const state = {
        show: null as string | null,
        status: 200,
        results: [] as string[][] | 'changed' | 'late',
        jobs: {} as Record<string, JobPage>,

        /** What a person with a session sees in the page of a job. */
        forms: {} as Record<string, ApplyPage>,
    };

    /** The applications this site received. */
    const sent: SentForm[] = [];
    const visits: string[] = [];
    const searches: Record<string, string>[] = [];

    /** The cookies that came with each page about jobs. */
    const jobCookies: string[] = [];
    const server = createServer((request, response) => {
        const { pathname, searchParams } = new URL(
            request.url ?? '/',
            'http://x',
        );
        const show = (body: string, status = 200) =>
            response
                .writeHead(status, {
                    'Content-Type': 'text/html; charset=utf-8',
                    'Set-Cookie': 'visitante=1; Path=/; Max-Age=86400',
                })
                .end(body);
        const go = (to: string, headers = {}) =>
            response.writeHead(302, { Location: to, ...headers }).end();
        visits.push(pathname);
        const submitted = /^\/submit\/(\d+)$/.exec(pathname)?.[1];

        if (submitted !== undefined) {
            const chunks: Buffer[] = [];
            request.on('data', (chunk: Buffer) => chunks.push(chunk));
            request.on('end', () => {
                sent.push(
                    JSON.parse(
                        Buffer.concat(chunks).toString('utf8'),
                    ) as SentForm,
                );
                const form = state.forms[submitted];

                // It got here, and the answer is lost on the way. It has to
                // begin, because without one the browser itself sends again.
                if (typeof form === 'object' && form.after === 'lost') {
                    response.writeHead(200, { 'Content-Length': 10 });
                    response.write('{', () => request.socket.destroy());
                } else {
                    show('');
                }
            });

            return;
        }

        request.resume();

        if (/^\/jobs\/(search|view)/.test(pathname)) {
            jobCookies.push(request.headers.cookie ?? '');
        }

        const id = /^\/jobs\/view\/(\d+)$/.exec(pathname)?.[1];

        const form = id === undefined ? undefined : state.forms[id];

        if (form !== undefined && request.headers.cookie?.includes(COOKIE)) {
            show(applyPage(id!, form));
        } else if (pathname === '/jobs/search') {
            const search = Object.fromEntries(searchParams);
            searches.push(search);
            let start = Number(search['start'] ?? 0);

            if (state.results === 'late') {
                return go('/captcha/late');
            }

            if (state.results === 'changed') {
                return show(changedPage);
            }

            const ids = state.results.find((page) => {
                start -= page.length;

                return start < 0;
            });
            show(ids ? resultsPage(ids, search['keywords']!) : emptyPage);
        } else if (id !== undefined) {
            const kind = state.jobs[id] ?? 'structured';

            switch (kind) {
                case 'gone':
                    return show(page('404', ''), 404);
                case 'elsewhere':
                    return go('/jobs/search?keywords=outras');
                case 'captcha':
                    return go('/captcha');
                case 'late':
                    return go('/captcha/late');
                case 'changed':
                    return show(changedPage);
                default:
                    show(jobPage(id, kind));
            }
        } else if (pathname === '/checkpoint/lg/login-submit') {
            go('/feed/', {
                'Set-Cookie': `li_at=${COOKIE}; Path=/; Max-Age=86400; HttpOnly`,
            });
        } else if (pathname === '/captcha/loading') {
            // The page begins, and the challenge is still on the way.
            const [start, end] = pages['/captcha']!.split(challenge);
            response.writeHead(200, {
                'Content-Type': 'text/html; charset=utf-8',
            });
            response.write(start);
            setTimeout(() => response.end(challenge + end), LATE_MS);
        } else if (pathname === '/away') {
            go(`http://localhost:${address.port}/jobs/`);
        } else if (pathname === '/feed/' && state.show !== null) {
            go(state.show);
        } else if (
            pathname === '/feed/' &&
            !request.headers.cookie?.includes(COOKIE)
        ) {
            go('/login');
        } else {
            response.writeHead(pages[pathname] ? state.status : 404, {
                'Content-Type': 'text/html; charset=utf-8',
            });
            response.end(pages[pathname] ?? page('404', ''));
        }
    });
    await new Promise<void>((resolve) =>
        server.listen(port, '127.0.0.1', resolve),
    );
    const address = server.address() as AddressInfo;
    const origin = `http://127.0.0.1:${address.port}`;
    const site: LinkedInSite = {
        origin,
        home: `${origin}/feed/`,
        hosts: ['127.0.0.1'],
        signInMs: 60_000,
        lookEveryMs: 50,
        betweenPagesMs: 0,
        pageMs: 5_000,
        // Only what never comes takes this long.
        confirmMs: 30_000,
        settleMs: 200,
        settleMaxMs: 5_000,
    };

    return {
        origin,
        site,
        state,
        visits,
        searches,
        jobCookies,
        sent,
        close: () => {
            server.closeAllConnections();
            server.close();
        },
    };
}

/** The browser of this computer, also on the Linux that runs the checks. */
export function testBrowser(): string {
    const path = [
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/microsoft-edge',
    ].find((candidate) => existsSync(candidate));

    if (path === undefined) {
        throw new Error('These tests need Edge or Chrome.');
    }

    return path;
}
