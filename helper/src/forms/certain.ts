import {
    answerFor,
    isCountryCode,
    isPhone,
    normalized,
    withoutCountryCode,
} from './answers.ts';
import type { Found, Known } from './answers.ts';
import type { Field } from './fields.ts';

/** What goes in the form of a company. Pay and the like are not in it. */
export type Facts = Pick<Known, 'contact' | 'links' | 'saved_answers'>;

const CONSENT =
    /\b(i (hereby )?(agree|consent|accept|acknowledge|certify|confirm|declare|authori[sz]e|understand)|do you (agree|consent|accept|acknowledge|certify|confirm|authori[sz]e)|consent|gdpr|rgpd|privacy|terms (of|and)|aceito|aceita|concordo|concorda|consinto|autorizo|autoriza|declaro|consentimento|privacidade|termos)\b/;
const PERSONAL =
    /\b(gender|sex|sexual|pronouns?|transgender|race|racial|ethnic(ity)?|hispanic|disabilit(y|ies)|disabled|veterans?|religio(n|us)|age|birth|birthday|nationality|citizenship|marital|pregnant|genero|sexo|raca|racial|etnia|etnica|deficiencia|religiao|idade|nascimento|nacionalidade|cidadania|estado civil|gravida)\b/;

/**
 * Declarations and personal characteristics. The person answers these in the
 * form each time, also when they kept an answer.
 */
export function isSensitive({ question, options }: Field): boolean {
    return [question, ...options]
        .map(normalized)
        .some((text) => CONSENT.test(text) || PERSONAL.test(text));
}

/** The answer when it is certain, or null. `fields` are the others there. */
export function certainAnswer(
    field: Field,
    fields: Field[],
    facts: Facts,
): Found | null {
    if (field.kind === 'agreement' || isSensitive(field)) {
        return null;
    }

    const known: Known = {
        ...facts,
        answers: [],
        preferences: {
            salary_amount: null,
            salary_period: null,
            notice_period_days: null,
            right_to_work_eu: null,
        },
    };
    const found = answerFor(field, known);

    if (found !== null) {
        // The code goes in its own field, when that one can be filled in.
        return found.source === 'profile' &&
            isPhone(field) &&
            fields.some(
                (other) =>
                    isCountryCode(other) && answerFor(other, known) !== null,
            )
            ? { ...found, values: found.values.map(withoutCountryCode) }
            : found;
    }

    if (field.kind !== 'text') {
        return null;
    }

    const value =
        fromName(field, fields, facts.contact.name) ?? fromLinks(field, facts);

    return value === null || value.length > (field.maxLength ?? Infinity)
        ? null
        : { values: [value], source: 'profile' };
}

const NAME = /^(name|your name|nome)$/;
const FIRST = /^(first|given) name$|^(primeiro nome|nome proprio)$/;
const LAST = /^(last|family) name$|^(surname|apelido|ultimo nome)$/;

function fromName(
    field: Field,
    fields: Field[],
    name: string | null,
): string | null {
    const question = normalized(field.question);
    const words = name?.trim().split(/\s+/) ?? [];

    // Beside a field for the last name, this one is for the first.
    if (NAME.test(question)) {
        return fields.some((other) => LAST.test(normalized(other.question)))
            ? null
            : name;
    }

    // Where a longer name divides would be a guess.
    if (words.length !== 2) {
        return null;
    }

    return FIRST.test(question)
        ? words[0]!
        : LAST.test(question)
          ? words[1]!
          : null;
}

const OF_SITE = [
    [/^(your )?linkedin( profile)?( url| link)?$/, 'linkedin.com'],
    [/^(your )?github( profile)?( url| link)?$/, 'github.com'],
] as const;
const OF_LABEL = [
    /^(portfolio|portefolio)( url| link)?$/,
    /^(personal )?(website|site)( url| link| pessoal)?$/,
];

function fromLinks(field: Field, { links }: Facts): string | null {
    const question = normalized(field.question);
    const host = OF_SITE.find(([rule]) => rule.test(question))?.[1];
    const label = OF_LABEL.find((rule) => rule.test(question));
    const matches = links.filter(({ label: name, url }) =>
        host === undefined
            ? label?.test(normalized(name))
            : URL.canParse(url) &&
              new URL(url).hostname.replace(/^([a-z]{2}|www)\./, '') === host,
    );

    return matches.length === 1 ? matches[0]!.url : null;
}
