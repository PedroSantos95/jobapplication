/// <reference lib="dom" />
// For the function that runs in the page.
import type { Locator } from 'playwright-core';

/** What a question accepts. An answer is a list of texts, empty when blank. */
export type Kind = 'text' | 'number' | 'choice' | 'multiple' | 'agreement';

/** The answer to an `agreement`, which is a box to tick. */
export const AGREED = 'yes';

/** A question of a form, with what it has now. */
export type Field = {
    question: string;
    kind: Kind;
    options: string[];
    required: boolean;
    maxLength: number | null;
    values: string[];

    /** The page says that something is wrong with it. */
    refused: boolean;
    control: 'text' | 'suggestions' | 'select' | 'boxes' | 'other';

    /** Where its elements are, among the controls of the form. */
    at: number[];

    /** It is in the page, but a person does not see it. */
    hidden?: boolean;
};

export type FileField = {
    label: string;
    required: boolean;
    at: number;

    /** The kinds of file it takes, as the page says it. Empty for any. */
    accept?: string;
};

/**
 * Selectors for a site that does not tie its questions to their fields:
 * `entry` is around one question, with its `label` inside.
 */
export type Layout = { entry: string; label: string; required?: string };

type Control = {
    at: number;
    tag: string;
    type: string;
    name: string;
    label: string;
    group: string;
    required: boolean;
    refused: boolean;
    value: string;
    checked: boolean;
    options: { text: string; chosen: boolean }[];
    maxLength: number;
    numeric: boolean;
    suggests: boolean;
    usable: boolean;
    hidden: boolean;
    accept: string;
};

const CONTROLS = 'input, select, textarea';
const MAX_QUESTION = 2_000;

/** What a page writes next to a label and is not part of the question. */
const MARKS = /^([*✱]|required|obrigatóri[oa]|optional|opcional)$/i;
const NO_CHOICE = /^(select|choose|selecion|escolh|--)/i;

/** Every question and file of a form, or of a step of it, in order. */
export async function readFields(
    form: Locator,
    layout: Layout | null = null,
): Promise<{ fields: Field[]; files: FileField[] }> {
    const controls = (await readControls(form, layout)).filter(
        ({ usable }) => usable,
    );
    const fields: Field[] = [];
    const files: FileField[] = [];
    const done = new Set<number>();

    for (const control of controls) {
        if (done.has(control.at)) {
            continue;
        }

        if (control.type === 'file') {
            files.push({
                label: question(control.group, control.label),
                required: control.required,
                at: control.at,
                accept: control.accept,
            });
        } else if (control.type === 'radio' || control.type === 'checkbox') {
            const boxes = controls.filter(
                (other) =>
                    other.type === control.type &&
                    (control.type === 'radio'
                        ? other.name === control.name
                        : other.at === control.at ||
                          (control.group !== '' &&
                              other.group === control.group)),
            );
            boxes.forEach(({ at }) => done.add(at));
            fields.push(boxesField(boxes));
        } else {
            fields.push(singleField(control));
        }
    }

    return { fields, files };
}

/** The questions that have no field this program can read, such as buttons. */
export async function readOtherQuestions(
    form: Locator,
    layout: Layout,
): Promise<{ question: string; required: boolean }[]> {
    const usable = (await readControls(form, layout))
        .filter((control) => control.usable)
        .map(({ at }) => at);
    const entries = await form.evaluate(
        (root, { layout, controls, usable }) => {
            const all = Array.from(root.querySelectorAll(controls));

            return Array.from(root.querySelectorAll<HTMLElement>(layout.entry))
                .filter(
                    (entry) =>
                        entry.getClientRects().length > 0 &&
                        !usable.some((at) => entry.contains(all[at] ?? null)),
                )
                .map((entry) => ({
                    text:
                        entry.querySelector<HTMLElement>(layout.label)
                            ?.innerText ?? '',
                    required:
                        layout.required !== undefined &&
                        entry.querySelector(layout.required) !== null,
                }));
        },
        { layout, controls: CONTROLS, usable },
    );

    return entries
        .map(({ text, required }) => ({
            question: question(text),
            required: required || /[*✱]\s*$/m.test(text),
        }))
        .filter((entry) => entry.question !== '');
}

function boxesField(boxes: Control[]): Field {
    const first = boxes[0]!;
    const shared = {
        required: boxes.some(({ required }) => required),
        refused: boxes.some(({ refused }) => refused),
        maxLength: null,
        control: 'boxes',
        at: boxes.map(({ at }) => at),
        hidden: boxes.every(({ hidden }) => hidden),
    } as const;

    if (first.type === 'checkbox' && boxes.length === 1) {
        return {
            ...shared,
            question: question(first.group, first.label),
            kind: 'agreement',
            options: [],
            values: first.checked ? [AGREED] : [],
        };
    }

    return {
        ...shared,
        question: question(first.group),
        kind: first.type === 'radio' ? 'choice' : 'multiple',
        options: boxes.map(({ label }) => question(label)),
        values: boxes
            .filter(({ checked }) => checked)
            .map(({ label }) => question(label)),
    };
}

function singleField(control: Control): Field {
    const shared = {
        question: question(control.label || control.group),
        required: control.required,
        refused: control.refused,
        at: [control.at],
        hidden: control.hidden,
    };

    if (control.tag === 'select') {
        const options = control.options
            .map(({ text, chosen }) => ({ text: question(text), chosen }))
            .filter(({ text }) => text !== '' && !NO_CHOICE.test(text));

        return {
            ...shared,
            kind: 'choice',
            options: options.map(({ text }) => text),
            maxLength: null,
            values: options
                .filter(({ chosen }) => chosen)
                .map(({ text }) => text),
            control: 'select',
        };
    }

    const plain = ['text', 'email', 'tel', 'url', 'number', 'textarea'];

    return {
        ...shared,
        kind: control.numeric ? 'number' : 'text',
        options: [],
        maxLength: control.maxLength > 0 ? control.maxLength : null,
        values: control.value.trim() === '' ? [] : [control.value.trim()],
        control: !plain.includes(control.type)
            ? 'other'
            : control.suggests
              ? 'suggestions'
              : 'text',
    };
}

/**
 * Put an answer in its field. Returns what the field has then, or null when it
 * did not take it, for example because this program does not know its kind.
 */
export async function fillField(
    form: Locator,
    field: Field,
    values: string[],
    layout: Layout | null = null,
): Promise<string[] | null> {
    if (sameValues(field.values, values)) {
        return values;
    }

    const element = (at: number) => form.locator(CONTROLS).nth(at);

    switch (field.control) {
        case 'text':
            await element(field.at[0]!).fill(values[0] ?? '');
            break;
        case 'suggestions':
            await element(field.at[0]!).fill(values[0] ?? '');

            if (
                values.length > 0 &&
                !(await pickSuggestion(form, values[0]!))
            ) {
                // Half an answer is worse than none.
                await element(field.at[0]!).fill('');

                return null;
            }

            break;
        case 'select': {
            const all = await element(field.at[0]!)
                .locator('option')
                .allTextContents();
            const index = all.findIndex((text) =>
                values.length === 0
                    ? question(text) === '' || NO_CHOICE.test(question(text))
                    : question(text) === values[0],
            );

            if (index === -1) {
                return null;
            }

            await element(field.at[0]!).selectOption({ index });
            break;
        }
        case 'boxes':
            for (const [index, at] of field.at.entries()) {
                const wanted = values.includes(
                    field.kind === 'agreement' ? AGREED : field.options[index]!,
                );

                // Pages often hide the box itself and draw another.
                await element(at).evaluate((box, on) => {
                    if ((box as HTMLInputElement).checked !== on) {
                        (box as HTMLInputElement).click();
                    }
                }, wanted);
            }

            break;
        case 'other':
            return null;
    }

    const now = (await readFields(form, layout)).fields.find(
        ({ at }) => at[0] === field.at[0],
    );

    if (now === undefined) {
        return null;
    }

    // Some pages put spaces in what one writes, such as a phone number.
    const plain = ([value = '']: string[]) => value.replace(/[\s().-]/g, '');
    const taken =
        field.control === 'suggestions'
            ? now.values.length === values.length
            : field.control === 'text'
              ? plain(now.values) === plain(values)
              : sameValues(now.values, values);

    return taken ? now.values : null;
}

/** Attach a file without a file window. The name is the one the page shows. */
export async function attachFile(
    form: Locator,
    { at }: FileField,
    file: { name: string; content: string },
): Promise<void> {
    await form
        .locator(CONTROLS)
        .nth(at)
        .setInputFiles({
            name: file.name,
            mimeType: 'application/pdf',
            buffer: Buffer.from(file.content, 'base64'),
        });
}

/** The one that says the same, or the only one that adds where it is. */
async function pickSuggestion(form: Locator, value: string): Promise<boolean> {
    const options = form.page().locator('[role=option]:visible');

    try {
        await options.first().waitFor({ timeout: 5_000 });
    } catch {
        return false;
    }

    const texts = (await options.allInnerTexts()).map((text) => question(text));
    const same = texts.filter((text) => text === value);
    const longer = texts.filter((text) => text.startsWith(`${value},`));
    const matches = same.length > 0 ? same : longer;

    if (matches.length !== 1) {
        return false;
    }

    await options.nth(texts.indexOf(matches[0]!)).click();

    return true;
}

function sameValues(one: string[], other: string[]): boolean {
    return (
        one.length === other.length &&
        one.every((value) => other.includes(value))
    );
}

/** The text of a label: each line once, without the marks around it. */
function question(...labels: string[]): string {
    const lines = labels
        .flatMap((label) => label.split('\n'))
        .map((line) =>
            line
                .replace(/\s+/g, ' ')
                .replace(/\s*[*✱]+\s*$/, '')
                .trim(),
        )
        .filter((line) => line !== '' && !MARKS.test(line));

    return [...new Set(lines)].join(' ').slice(0, MAX_QUESTION).trim();
}

/** Runs in the page, so it cannot use anything from outside. */
function readControls(
    form: Locator,
    layout: Layout | null,
): Promise<Control[]> {
    return form.locator(CONTROLS).evaluateAll(
        (elements, layout) =>
            elements.map((element, at) => {
                const input = element as HTMLInputElement;
                const shown = (node: Element | null | undefined) =>
                    (node?.getClientRects().length ?? 0) > 0;
                // Also not outside the page, transparent or too small to see.
                const seen = (node: Element | null | undefined) => {
                    if (
                        !node ||
                        !shown(node) ||
                        node.closest('[aria-hidden=true]')
                    ) {
                        return false;
                    }

                    const { width, height, right, bottom } =
                        node.getBoundingClientRect();

                    return (
                        width >= 5 &&
                        height >= 5 &&
                        right + window.scrollX > 0 &&
                        bottom + window.scrollY > 0 &&
                        node.checkVisibility({
                            opacityProperty: true,
                            visibilityProperty: true,
                        })
                    );
                };
                const textOf = (node: Element | null | undefined) =>
                    (node as HTMLElement | null | undefined)?.innerText ?? '';
                const named = (ids: string | null) =>
                    (ids ?? '')
                        .split(/\s+/)
                        .filter((id) => id !== '')
                        .map((id) => textOf(document.getElementById(id)))
                        .join('\n');
                const tag = element.tagName.toLowerCase();
                const type = tag === 'input' ? input.type : tag;
                const label = input.labels?.[0];
                const box = type === 'radio' || type === 'checkbox';
                const group = element.closest(
                    'fieldset, [role=radiogroup], [role=group]',
                );
                const legend = group?.querySelector('legend');
                const entry = layout && element.closest(layout.entry);
                const entryLabel = entry
                    ? textOf(entry.querySelector(layout.label))
                    : '';
                const groupLabel =
                    (group
                        ? textOf(legend) ||
                          named(group.getAttribute('aria-labelledby')) ||
                          (group.getAttribute('aria-label') ?? '')
                        : '') || (box || type === 'file' ? entryLabel : '');
                const suggests =
                    element.getAttribute('role') === 'combobox' ||
                    element.hasAttribute('aria-autocomplete');
                const ownLabel =
                    (box || type === 'file' ? '' : entryLabel) ||
                    textOf(label) ||
                    named(element.getAttribute('aria-labelledby')) ||
                    element.getAttribute('aria-label') ||
                    (box ? input.value : '') ||
                    element.getAttribute('placeholder') ||
                    '';
                const marked = (text: string) =>
                    /[*✱]\s*$/m.test(text) ||
                    /^\s*(required|obrigatóri[oa])\s*$/im.test(text);
                const says = (node: Element | null | undefined, name: string) =>
                    node?.getAttribute(name) === 'true';
                const complains = (node: Element | null | undefined) =>
                    says(node, 'aria-invalid') ||
                    ['aria-describedby', 'aria-errormessage']
                        .flatMap((name) =>
                            (node?.getAttribute(name) ?? '').split(/\s+/),
                        )
                        .map((id) => document.getElementById(id))
                        .some(
                            (note) =>
                                shown(note) &&
                                textOf(note).trim() !== '' &&
                                (note?.getAttribute('role') === 'alert' ||
                                    /error/i.test(note?.outerHTML ?? '')),
                        );

                return {
                    at,
                    tag,
                    type,
                    name: input.name,
                    label: ownLabel,
                    group: groupLabel,
                    required:
                        input.required ||
                        says(element, 'aria-required') ||
                        says(group, 'aria-required') ||
                        (layout?.required !== undefined &&
                            !!entry?.querySelector(layout.required)) ||
                        marked(ownLabel) ||
                        (box && marked(groupLabel)),
                    refused: complains(element) || (box && complains(group)),
                    // Some lists show the choice beside the field and empty it.
                    value:
                        input.value ||
                        (suggests
                            ? textOf(
                                  element
                                      .closest('[class*=control]')
                                      ?.querySelector(
                                          '[class*=single-value], [class*=singleValue]',
                                      ),
                              )
                            : ''),
                    checked: input.checked === true,
                    options:
                        tag === 'select'
                            ? Array.from(
                                  (element as HTMLSelectElement).options,
                                  (option) => ({
                                      text: option.disabled ? '' : option.text,
                                      chosen: option.selected,
                                  }),
                              )
                            : [],
                    maxLength: input.maxLength ?? -1,
                    numeric:
                        type === 'number' ||
                        /^(numeric|decimal)$/.test(input.inputMode) ||
                        /numeric/i.test(input.id),
                    suggests,
                    hidden: !(
                        seen(element) ||
                        ((box || suggests) &&
                            (seen(label) || seen(element.parentElement)))
                    ),
                    accept: input.accept ?? '',
                    usable:
                        !input.disabled &&
                        ![
                            'hidden',
                            'submit',
                            'button',
                            'reset',
                            'image',
                        ].includes(type) &&
                        (type === 'file' ||
                            shown(element) ||
                            (box && shown(label))),
                };
            }),
        layout,
    );
}
