/**
 * Builds the installer for Windows: the program with the icon, the official
 * Node and the helper as it is in this repository. It needs only what Windows
 * has and the packages of the helper.
 *
 *   node installer/build.ts [--out <folder>] [--id <id>] [--name <name>] [--version <x.y.z>]
 *
 * `--id`, `--name` and `--version` are for trying an installer beside a real
 * one, or an update.
 */
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { mkdir, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import messages from '../lang/pt_PT.json' with { type: 'json' };
import manifest from '../package.json' with { type: 'json' };
import { runProgram } from '../src/process.ts';

/** Change both hashes with the version. The first is in SHASUMS256.txt. */
const NODE = {
    version: 'v24.24.0',
    program: '48d1892809ac34d21aed7b21b3fbf6d6a4273b34a6637215e02f2d8fcefcb38e',
    license: '0d3371e921ea91519c5fb046f169eb2fb3ac3a9cee53d06a7e87604425dc491b',
};

const helper = fileURLToPath(new URL('..', import.meta.url));
const repository = join(helper, '..');

const { values: options } = parseArgs({
    options: {
        out: { type: 'string', default: join(helper, 'build') },
        id: { type: 'string', default: 'candidaturas-helper' },
        name: { type: 'string', default: `Ajudante ${productName()}` },
        version: { type: 'string', default: manifest.version },
    },
});

if (!/^[a-z][a-z0-9-]{2,60}$/.test(options.id)) {
    throw new Error('--id has lower case letters, numbers and hyphens.');
}

if (!/^\d+\.\d+\.\d+$/.test(options.version)) {
    throw new Error('--version is like 1.2.3.');
}

const out = resolve(options.out);
const { id, name, version } = options;
await mkdir(out, { recursive: true });

/** The product name is a setting of the web app, and nowhere else. */
function productName(): string {
    const [, found] =
        /^\s*'name' => '([^'"]+)',$/m.exec(
            readFileSync(join(repository, 'config', 'app.php'), 'utf8'),
        ) ?? [];

    if (found === undefined) {
        throw new Error('config/app.php has no product name.');
    }

    return found;
}

function sha256(content: Uint8Array): string {
    return createHash('sha256').update(content).digest('hex');
}

/** From this computer or from the address, but only with the right content. */
async function pinned(
    file: string,
    hash: string,
    address: string,
    local?: string,
): Promise<string> {
    const saved = join(out, file);

    for (const path of [local, saved]) {
        if (path && existsSync(path) && sha256(readFileSync(path)) === hash) {
            return path;
        }
    }

    const response = await fetch(address);
    const content = new Uint8Array(await response.arrayBuffer());

    if (!response.ok || sha256(content) !== hash) {
        throw new Error(`${address} is not what was expected.`);
    }

    await writeFile(saved, content);

    return saved;
}

/** The packages the helper needs to run on Windows, from the lock file. */
function packages(): string[] {
    const { packages: all } = JSON.parse(
        readFileSync(join(helper, 'package-lock.json'), 'utf8'),
    ) as {
        packages: Record<
            string,
            { dev?: boolean; os?: string[]; cpu?: string[]; libc?: string[] }
        >;
    };

    return Object.entries(all)
        .filter(
            ([path, { dev, os = ['win32'], cpu = ['x64'], libc }]) =>
                path !== '' &&
                !dev &&
                libc === undefined &&
                os.includes('win32') &&
                cpu.includes('x64'),
        )
        .map(([path]) => path);
}

async function run(what: string, file: string, args: string[]): Promise<void> {
    const { code, stdout, stderr } = await runProgram(
        { file, args: [] },
        args,
        { cwd: out, env: process.env, timeoutMs: 10 * 60_000 },
    );

    if (code !== 0) {
        throw new Error(`${what} failed.\n${stdout}\n${stderr}`);
    }
}

/** For a text between double quotes in a script of Inno Setup. */
function quoted(text: string): string {
    return `"${text.replaceAll('"', '""')}"`;
}

const node = await pinned(
    'node.exe',
    NODE.program,
    `https://nodejs.org/dist/${NODE.version}/win-x64/node.exe`,
    process.execPath,
);
const nodeLicense = await pinned(
    'node-LICENSE',
    NODE.license,
    `https://raw.githubusercontent.com/nodejs/node/${NODE.version}/LICENSE`,
);

await writeFile(
    join(out, 'installation.json'),
    `${JSON.stringify({ id, name }, null, 4)}\n`,
);
await writeFile(
    join(out, 'package.json'),
    `${JSON.stringify({ name: manifest.name, version, private: true, type: 'module' }, null, 4)}\n`,
);
await writeFile(
    join(out, 'AssemblyInfo.cs'),
    ['Title', 'Product', 'Description']
        .map(
            (part) =>
                `[assembly: System.Reflection.Assembly${part}(@"${name.replaceAll('"', '""')}")]`,
        )
        .concat(`[assembly: System.Reflection.AssemblyVersion("${version}.0")]`)
        .join('\n'),
);

const icon = join(repository, 'public', 'favicon.ico');
const program = join(out, `${id}.exe`);
await run(
    'The compiler of Windows',
    join(
        process.env['SystemRoot'] ?? 'C:\\Windows',
        'Microsoft.NET',
        'Framework64',
        'v4.0.30319',
        'csc.exe',
    ),
    [
        '/nologo',
        '/target:winexe',
        '/optimize+',
        '/warn:4',
        '/warnaserror+',
        '/codepage:65001',
        `/out:${program}`,
        `/win32icon:${icon}`,
        `/win32manifest:${join(helper, 'windows', 'app.manifest')}`,
        '/reference:System.Web.Extensions.dll',
        join(out, 'AssemblyInfo.cs'),
        ...readdirSync(join(helper, 'windows'))
            .filter((file) => file.endsWith('.cs'))
            .map((file) => join(helper, 'windows', file)),
    ],
);

const files: [source: string, folder: string, name?: string][] = [
    [program, ''],
    [join(out, 'installation.json'), ''],
    [node, 'node'],
    [nodeLicense, 'node', 'LICENSE'],
    [join(out, 'package.json'), 'helper'],
    [join(helper, 'src', '*'), 'helper\\src'],
    [join(helper, 'lang', '*'), 'helper\\lang'],
    [
        join(repository, 'contracts', 'helper-tasks', '*'),
        'contracts\\helper-tasks',
    ],
    ...packages().map((path): [string, string] => [
        join(helper, path, '*'),
        join('helper', path),
    ]),
];
await writeFile(
    join(out, 'files.iss'),
    files
        .map(
            ([source, folder, rename]) =>
                `Source: ${quoted(source)}; DestDir: ${quoted(join('{app}', folder))}; Flags: ignoreversion${source.endsWith('*') ? ' recursesubdirs' : ''}${rename ? `; DestName: ${quoted(rename)}` : ''}`,
        )
        .join('\n'),
);
// Inno Setup reads a file as UTF-8 when it starts with this mark.
await writeFile(
    join(out, 'values.iss'),
    `\uFEFF${Object.entries({
        Id: id,
        Name: name,
        Version: version,
        IconFile: icon,
        FilesList: join(out, 'files.iss'),
        ConfirmUninstall: messages['installer.confirm_uninstall'],
        QuitFailed: messages['installer.quit_failed'],
        RemoveFailed: messages['installer.remove_failed'],
        OpenText: messages['installer.open'],
    })
        .map(([key, value]) => `#define ${key} ${quoted(value)}`)
        .join(
            '\n',
        )}\n#include ${quoted(join(helper, 'installer', 'helper.iss'))}\n`,
);
await run(
    'Inno Setup',
    join(
        dirname(
            createRequire(import.meta.url).resolve('innosetup/package.json'),
        ),
        'bin',
        'ISCC.exe',
    ),
    ['/Q', `/O${out}`, join(out, 'values.iss')],
);

const setup = `${id}-${version}-setup.exe`;
const content = readFileSync(join(out, setup));
const sum = `${sha256(content)}  ${setup}\n`;
await writeFile(join(out, 'SHA256SUMS.txt'), sum);
console.log(
    `${join(out, setup)}\n${(content.length / 1024 / 1024).toFixed(1)} MB\n${sum}`,
);
