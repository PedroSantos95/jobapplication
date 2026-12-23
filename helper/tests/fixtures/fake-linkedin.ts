import { existsSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import type { LinkedInSite } from '../../src/linkedin/tasks.ts';

export const PASSWORD = 'palavra-passe-sintetica';
export const COOKIE = 'cookie-sintetico';

const page = (title: string, body: string) =>
    `<!doctype html><html lang="pt"><meta charset="utf-8"><title>${title}</title><body style="font:16px system-ui;max-width:40rem;margin:4rem auto"><p>Página de teste que imita o LinkedIn.</p><h1>${title}</h1>${body}</body></html>`;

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
    '/captcha': page(
        'Só mais um passo',
        '<iframe src="/captcha-frame" width="300" height="200"></iframe>',
    ),
    '/restricted': page('Your account has been restricted', ''),
    '/aviso': page('Detetámos atividade invulgar na sua conta', ''),
};

/**
 * A local site that imitates the pages of LinkedIn the helper has to know.
 * `show` makes the home page go to another one.
 */
export async function startFakeLinkedIn(port = 0) {
    const state = { show: null as string | null, status: 200 };
    const visits: string[] = [];
    const server = createServer((request, response) => {
        const { pathname } = new URL(request.url ?? '/', 'http://x');
        const go = (to: string, headers = {}) =>
            response.writeHead(302, { Location: to, ...headers }).end();
        visits.push(pathname);
        request.resume();

        if (pathname === '/checkpoint/lg/login-submit') {
            go('/feed/', {
                'Set-Cookie': `li_at=${COOKIE}; Path=/; Max-Age=86400; HttpOnly`,
            });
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
        home: `${origin}/feed/`,
        hosts: ['127.0.0.1'],
        signInMs: 60_000,
        lookEveryMs: 50,
    };

    return {
        origin,
        site,
        state,
        visits,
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
