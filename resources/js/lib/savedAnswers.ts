import type { FormAnswer } from './linkedInApply.ts';

export type SavedAnswer = Pick<FormAnswer, 'question' | 'kind' | 'values'> & {
    id: number;
    updated_at: string;
};

/** An answer as one types it, with one option on each line. */
export function toAnswerText({ values }: Pick<SavedAnswer, 'values'>): string {
    return values.join('\n');
}

export function toAnswerValues(
    kind: SavedAnswer['kind'],
    text: string,
): string[] {
    if (kind === 'multiple') {
        return text
            .split('\n')
            .map((line) => line.trim())
            .filter((line) => line !== '');
    }

    const answer = text.trim();

    return answer === ''
        ? []
        : [kind === 'number' ? answer.replace(',', '.') : answer];
}
