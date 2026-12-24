import { relative } from 'node:path';

const escape = (text) =>
    text
        .replaceAll('%', '%25')
        .replaceAll('\r', '%0D')
        .replaceAll('\n', '%0A')
        .replaceAll(':', '%3A')
        .replaceAll(',', '%2C');

/**
 * A second reporter for `node --test`. In GitHub Actions it names the tests
 * that failed in annotations, which can be read without the log. Only names:
 * the messages of a failure may have values.
 */
export default async function* annotateTests(source) {
    for await (const { type, data } of source) {
        if (
            type === 'test:fail' &&
            process.env.GITHUB_ACTIONS === 'true' &&
            !data.todo
        ) {
            const file = relative(
                process.env.GITHUB_WORKSPACE ?? process.cwd(),
                data.file ?? '',
            ).replaceAll('\\', '/');

            yield `\n::error file=${escape(file)},line=${data.line ?? 1}::Test failed: ${escape(data.name)}\n`;
        }
    }
}
