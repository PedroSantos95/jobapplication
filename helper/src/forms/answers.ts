import { AGREED } from './fields.ts';
import type { Field, Kind } from './fields.ts';

export type Answer = { question: string; kind: Kind; values: string[] };

/** What may be written without asking: the rest is a question for the person. */
export type Known = {
    contact: Record<'name' | 'email' | 'phone' | 'location', string | null>;
    links: { label: string; url: string }[];
    preferences: {
        /** Gross, in euros. */
        salary_amount: number | null;
        salary_period: 'year' | 'month' | null;
        notice_period_days: number | null;
        right_to_work_eu: boolean | null;
    };

    /** Given for this application. They come before anything else. */
    answers: Answer[];
    saved_answers: Answer[];
};

export type Source = 'profile' | 'preferences' | 'answered' | 'saved' | 'blank';

export type Found = { values: string[]; source: Source };

/**
 * The answer to a question when it is certain, by fixed rules, or null. The
 * rules match whole questions. One that says anything more is not the same
 * question, so the person answers it.
 */
export function answerFor(field: Field, known: Known): Found | null {
    const from = (answers: Answer[], as: Kind = field.kind) =>
        answers.find(
            ({ question, kind }) =>
                kind === as &&
                normalized(question) === normalized(field.question),
        )?.values;
    const given = from(known.answers);

    if (given !== undefined && fits(field, given)) {
        return { values: given, source: given.length ? 'answered' : 'blank' };
    }

    // What the person wrote by hand is text, whatever the form asks for. It
    // never ticks a box, and options need exactly the same words.
    const written =
        field.kind === 'number' || field.kind === 'choice'
            ? from(known.saved_answers, 'text')
            : undefined;

    for (const [source, values] of [
        ['profile', fromContact(field, known)],
        ['preferences', fromPreferences(field, known.preferences)],
        ['saved', from(known.saved_answers)],
        ['saved', written],
    ] as const) {
        if (values && values.length > 0 && fits(field, values)) {
            return { values, source };
        }
    }

    return null;
}

/** Without accents, case, spaces and the marks at the end. */
export function normalized(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/[\s?:*.✱]+$/, '');
}

function fits(field: Field, values: string[]): boolean {
    if (values.length === 0) {
        return !field.required;
    }

    switch (field.kind) {
        case 'text':
            return values[0]!.length <= (field.maxLength ?? Infinity);
        case 'number':
            return /^-?\d+(\.\d+)?$/.test(values[0]!);
        case 'agreement':
            return values[0] === AGREED;
        default:
            // Twice the same option would not say which.
            return values.every(
                (value) =>
                    field.options.filter((option) => option === value)
                        .length === 1,
            );
    }
}

const EMAIL = /^(e-?mail|(e-?mail address|endereco de e-?mail))$/;
const PHONE =
    /^((mobile |cell )?phone( number)?|mobile number|(numero de )?(telefone|telemovel)( celular)?)$/;
const COUNTRY_CODE =
    /^(phone country code|country code|(codigo|indicativo)( telefonico)? d[oe] pais( do telefone)?)$/;
const FULL_NAME = /^((your )?full name|nome completo)$/;
const PLACE =
    /^(location|location \(city\)|current location|localizacao|localizacao \(cidade\))$/;

function fromContact(field: Field, { contact, links }: Known): string[] | null {
    const question = normalized(field.question);
    const { phone, email } = contact;
    const link = links.filter(({ label }) => normalized(label) === question);

    if (EMAIL.test(question)) {
        return one(email);
    }

    if (COUNTRY_CODE.test(question) && field.kind === 'choice') {
        const countries = field.options.filter((option) =>
            hasCode(phone, /\(?\+(\d{1,4})\)?/.exec(option)?.[1]),
        );

        // +1 is of more than one country.
        return countries.length === 1 ? countries : null;
    }

    if (field.kind !== 'text') {
        return null;
    }

    if (PHONE.test(question)) {
        return one(phone);
    }

    if (FULL_NAME.test(question)) {
        return one(contact.name);
    }

    if (PLACE.test(question)) {
        // The page may already say it with the region and the country.
        const shown = field.values[0] ?? '';

        return contact.location !== null &&
            normalized(shown).startsWith(`${normalized(contact.location)},`)
            ? [shown]
            : one(contact.location);
    }

    return link.length === 1 ? [link[0]!.url] : null;
}

function one(value: string | null): string[] | null {
    return value === null || value === '' ? null : [value];
}

function hasCode(phone: string | null, code: string | undefined): boolean {
    return (
        code !== undefined &&
        phone !== null &&
        new RegExp(`^\\+${code}[\\s().-]`).test(phone)
    );
}

/** When the form asks for the code of the country apart. */
export function withoutCountryCode(phone: string): string {
    return phone.replace(/^\+\d{1,4}[\s().-]+/, '');
}

export function isPhone(field: Field): boolean {
    return field.kind === 'text' && PHONE.test(normalized(field.question));
}

export function isCountryCode(field: Field): boolean {
    return COUNTRY_CODE.test(normalized(field.question));
}

const SALARY = [
    /^(what (is|are) your )?(gross )?(expected|desired) (gross )?(annual|yearly|monthly) (gross )?(salary|compensation)( expectations?)?( \(?(in )?(eur|euros?|€)\)?)?$/,
    /^(what (is|are) your )?(gross )?(annual|yearly|monthly) (gross )?(salary|compensation) expectations?( \(?(in )?(eur|euros?|€)\)?)?$/,
    /^((qual e )?(a |o )?(sua |seu )?)?(expectativa salarial|salario pretendido|salario desejado|pretensao salarial)( brut[oa])? (anual|mensal)( brut[oa])?( \(?(em )?(eur|euros?|€)\)?)?$/,
];
const NOTICE = [
    /^(what is your |how long is your )?notice period (\(?in days\)?|\(days\))$/,
    /^((qual e )?o seu )?(periodo de )?(aviso previo|pre-aviso) \(?(em )?dias\)?$/,
];
const RIGHT_TO_WORK = [
    /^(are you (legally )?(authori[sz]ed|eligible|entitled) to work|do you have (the )?(legal )?(right|authori[sz]ation|permission) to work) in (?<where>the european union|the eu|portugal)$/,
    /^(tem|possui) (o )?(direito|autorizacao|permissao)( legal)? (a|para|de) trabalhar (?<where>na uniao europeia|na ue|em portugal)$/,
];
const YES = ['yes', 'sim'];
const NO = ['no', 'nao'];

/** Pay, notice and the right to work only when the question is exactly that. */
function fromPreferences(
    field: Field,
    preferences: Known['preferences'],
): string[] | null {
    const question = normalized(field.question);
    const writes = field.kind === 'text' || field.kind === 'number';

    // The preference is gross and in euros, so the question has to say both.
    if (
        writes &&
        /gross|brut/.test(question) &&
        /eur|€/.test(question) &&
        SALARY.some((rule) => rule.test(question))
    ) {
        const period = /month|mensal/.test(question) ? 'month' : 'year';

        return preferences.salary_period === period
            ? number(preferences.salary_amount)
            : null;
    }

    if (writes && NOTICE.some((rule) => rule.test(question))) {
        return number(preferences.notice_period_days);
    }

    const where = RIGHT_TO_WORK.map((rule) => rule.exec(question)).find(
        (match) => match !== null,
    )?.groups?.['where'];
    const right = preferences.right_to_work_eu;

    // Without the right in the whole Union there may still be one in Portugal.
    if (
        field.kind !== 'choice' ||
        field.options.length !== 2 ||
        where === undefined ||
        right === null ||
        (!right && where.includes('portugal'))
    ) {
        return null;
    }

    return field.options.filter((option) =>
        (right ? YES : NO).includes(normalized(option)),
    );
}

function number(value: number | null): string[] | null {
    return value === null ? null : [String(value)];
}
