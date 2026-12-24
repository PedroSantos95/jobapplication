/**
 * Installs, uses, updates and uninstalls the helper for real, in a folder of
 * its own, and looks for what is left behind.
 *
 *   node installer/check.ts <setup.exe> <newer setup.exe>
 *
 * Build both with an `--id` that is not the one of a real installation. The
 * web app and Claude are fakes. It refuses to start when it finds anything
 * with that id on the computer.
 */
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join, resolve } from 'node:path';
import test from 'node:test';
import type { Task } from '../src/api.ts';
import { WindowsLinkStore } from '../src/link.ts';
import { fakeWebApp, TOKEN } from '../tests/fixtures/web-app.ts';
import { until } from '../tests/fixtures/helpers.ts';

const [first, second] = process.argv.slice(2).map((file) => resolve(file));

if (first === undefined || second === undefined) {
    throw new Error('Give the two installers.');
}

const parts = (file: string) =>
    /^([a-z0-9-]+)-(\d+\.\d+\.\d+)-setup\.exe$/.exec(basename(file)) ?? [];
const [, id = '', oldVersion] = parts(first);
const [, otherId, newVersion] = parts(second);

if (id === '' || id === 'candidaturas-helper' || otherId !== id) {
    throw new Error('Build both with the same --id, and not the real one.');
}

const RUN = 'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Run';
const APPROVED =
    'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Explorer\\StartupApproved\\Run';
const UNINSTALL =
    'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall';

const scratch = mkdtempSync(join(tmpdir(), `${id}-check-`));
const app = join(scratch, 'app');
const bin = join(scratch, 'bin');
const local = join(scratch, 'local');
const windows = process.env['SystemRoot'] ?? 'C:\\Windows';
const store = new WindowsLinkStore(id);

// Nothing here finds the real AIs or the files of the person. Windows also
// follows it for the Start menu.
const env: NodeJS.ProcessEnv = {
    ...process.env,
    PATH: `${bin};${join(windows, 'System32')}`,
    LOCALAPPDATA: local,
    USERPROFILE: scratch,
};
delete env['Path'];

function system(program: string, ...args: string[]): string | null {
    const { status, stdout } = spawnSync(
        join(windows, 'System32', program),
        args,
        { encoding: 'utf8' },
    );

    return status === 0 ? stdout : null;
}

function processes(): string[] {
    const list = spawnSync(
        join(windows, 'System32/WindowsPowerShell/v1.0/powershell.exe'),
        [
            '-NoProfile',
            '-Command',
            'Get-CimInstance Win32_Process | ForEach-Object { $_.ExecutablePath }',
        ],
        { encoding: 'utf8' },
    ).stdout.split(/\r?\n/);

    return list.filter((path) =>
        path.toLowerCase().startsWith(scratch.toLowerCase()),
    );
}

const count = (name: string) =>
    processes().filter((path) => basename(path) === name).length;

/** Everything the helper could leave on the computer. */
async function traces(): Promise<string[]> {
    const shortcut = join(
        'Microsoft/Windows/Start Menu/Programs',
        `${name()}.lnk`,
    );
    const real = process.env['LOCALAPPDATA']!;

    return [
        ...(system('reg.exe', 'query', RUN, '/v', id) ? ['Run'] : []),
        ...(system('reg.exe', 'query', APPROVED, '/v', id) ? ['Approved'] : []),
        ...(system('reg.exe', 'query', `${UNINSTALL}\\${id}_is1`)
            ? ['Uninstall']
            : []),
        ...((await store.read()) === null ? [] : ['Credential Manager']),
        ...[
            join(process.env['APPDATA']!, shortcut),
            join(scratch, 'AppData/Roaming', shortcut),
            app,
            join(local, id),
            join(real, id),
            join(real, 'Programs', id),
        ].filter((path) => existsSync(path)),
        ...processes(),
    ];
}

/** The name goes in the installer, so it is read once installed. */
let installedName = id;
const name = () => installedName;

function task(taskId: string): Task {
    return {
        id: taskId,
        type: 'ai_check',
        version: 1,
        attempt: 1,
        input: { prompt: 'segredo-do-pedido' },
        lease_seconds: 60,
        ai_provider: 'claude',
    };
}

function run(file: string, ...args: string[]): Promise<number | null> {
    return new Promise((done, fail) => {
        spawn(file, args, { env, stdio: 'ignore' })
            .once('error', fail)
            .once('close', done);
    });
}

const install = (setup: string) =>
    run(
        setup,
        '/VERYSILENT',
        '/SUPPRESSMSGBOXES',
        '/NORESTART',
        `/DIR=${app}`,
        `/LOG=${join(scratch, `${basename(setup)}.log`)}`,
    );

const open = () => run(join(app, `${id}.exe`), '--background');

/** Stands in for `claude`. While the file `hang` exists it never answers. */
function makeFakeClaude(): void {
    mkdirSync(bin);
    writeFileSync(
        join(bin, 'claude.cs'),
        `using System; using System.IO; using System.Threading;
static class Fake { static void Main(string[] args) {
  if (args[0] == "auth") { Console.WriteLine("{\\"loggedIn\\":true}"); return; }
  Console.In.ReadToEnd();
  while (File.Exists(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "hang"))) Thread.Sleep(100);
  Console.WriteLine("{\\"subtype\\":\\"success\\",\\"structured_output\\":{\\"answer\\":\\"Tudo pronto.\\"},\\"modelUsage\\":{}}");
} }`,
    );
    const { status, stdout } = spawnSync(
        join(windows, 'Microsoft.NET/Framework64/v4.0.30319/csc.exe'),
        ['/nologo', `/out:${join(bin, 'claude.exe')}`, join(bin, 'claude.cs')],
        { encoding: 'utf8' },
    );
    assert.equal(status, 0, stdout);
}

await test('install, use, update and uninstall', async (context) => {
    assert.deepEqual(await traces(), [], 'It is already on this computer.');
    makeFakeClaude();
    const tasks: Task[] = [];
    const web = await fakeWebApp(context, tasks);
    const next = () => web.of('next').length;

    await context.test('installs for this person only', async () => {
        assert.equal(await install(first), 0);
        installedName = (
            JSON.parse(
                readFileSync(join(app, 'installation.json'), 'utf8'),
            ) as { name: string }
        ).name;
        assert.ok((await traces()).some((trace) => trace.endsWith('.lnk')));
        // Starting with Windows is a choice.
        assert.equal(system('reg.exe', 'query', RUN, '/v', id), null);
        assert.deepEqual(processes(), []);
    });

    await context.test('works in the background, once', async () => {
        await store.write({ server: web.address, token: TOKEN });
        void open();
        await until(() => next() > 0, 'the first request');
        assert.equal(web.versions[0], oldVersion);

        tasks.push(task('a'));
        await until(() => web.of('result').length === 1, 'the result');
        assert.deepEqual(web.of('result')[0]!.body['result'], {
            answer: 'Tudo pronto.',
        });

        assert.equal(await open(), 0);
        assert.equal(count(`${id}.exe`), 1);
        assert.equal(count('node.exe'), 1);
    });

    await context.test('comes back when the helper fails', async () => {
        system('taskkill.exe', '/f', '/fi', `PID eq ${await nodePid()}`);
        const before = next();
        await until(() => next() > before, 'it to come back');
        assert.equal(count('node.exe'), 1);
    });

    await context.test(
        'quits soon when there is nothing to finish',
        async () => {
            const start = Date.now();
            assert.equal(await run(join(app, `${id}.exe`), '--quit'), 0);
            assert.deepEqual(processes(), []);
            console.log(`Quit after ${Date.now() - start} ms.`);
            const before = next();
            void open();
            await until(() => next() > before, 'it to start again');
        },
    );

    await context.test('an update gives the task back first', async () => {
        writeFileSync(join(bin, 'hang'), '');
        tasks.push(task('b'));
        await until(() => count('claude.exe') === 1, 'the task');

        assert.equal(await install(second), 0);
        assert.deepEqual(web.of('stop').at(-1)!.body, {
            attempt: 1,
            state: 'queued',
            error_code: 'helper_stopped',
        });
        assert.deepEqual(processes(), []);
        assert.equal((await store.read())?.token, TOKEN);

        const before = next();
        void open();
        await until(() => next() > before, 'the new version');
        assert.equal(web.versions.at(-1), newVersion);
    });

    await context.test('uninstalling leaves nothing', async () => {
        assert.ok(existsSync(join(local, id, 'events.log')));
        // As when the person had chosen to start it with Windows.
        for (const key of [RUN, APPROVED]) {
            system('reg.exe', 'add', key, '/v', id, '/d', 'x', '/f');
        }

        assert.equal(
            await run(
                join(app, 'unins000.exe'),
                '/VERYSILENT',
                '/SUPPRESSMSGBOXES',
                '/NORESTART',
            ),
            0,
        );
        // It deletes itself a moment after it ends.
        const end = Date.now() + 20_000;
        while ((await traces()).length > 0 && Date.now() < end) {
            await new Promise((done) => setTimeout(done, 500));
        }

        assert.deepEqual(await traces(), []);
    });
});

async function nodePid(): Promise<number> {
    const { stdout } = spawnSync(
        join(windows, 'System32/WindowsPowerShell/v1.0/powershell.exe'),
        [
            '-NoProfile',
            '-Command',
            `(Get-CimInstance Win32_Process | Where-Object { $_.ExecutablePath -like '${app}*node.exe' }).ProcessId`,
        ],
        { encoding: 'utf8' },
    );

    return Number(stdout.trim());
}
