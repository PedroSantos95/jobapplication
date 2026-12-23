import { t } from './i18n.ts';

export type CareerFactKind =
    | 'contact'
    | 'summary'
    | 'experience'
    | 'achievement'
    | 'education'
    | 'skill'
    | 'language'
    | 'certification'
    | 'project'
    | 'link'
    | 'preferences';

type FactValue = string | number | boolean | string[] | null;

export type CareerFact = {
    id: string;
    kind: CareerFactKind;
    parent_id: string | null;
    confirmed: boolean;
    data: Record<string, FactValue>;
};

export type MissingItem =
    | 'contact'
    | 'summary'
    | 'background'
    | 'achievements'
    | 'skills';

export type Option = { value: string; label: string };

export type FactField = {
    name: string;
    label: string;
    type:
        | 'text'
        | 'email'
        | 'tel'
        | 'url'
        | 'number'
        | 'textarea'
        | 'lines'
        | 'month'
        | 'select';
    required?: boolean;
    help?: string;
    options?: Option[];
    autocomplete?: string;
};

const levels: Option[] = [
    { value: 'native', label: t('career_profile.level.native') },
    { value: 'C2', label: t('career_profile.level.C2') },
    { value: 'C1', label: t('career_profile.level.C1') },
    { value: 'B2', label: t('career_profile.level.B2') },
    { value: 'B1', label: t('career_profile.level.B1') },
    { value: 'A2', label: t('career_profile.level.A2') },
    { value: 'A1', label: t('career_profile.level.A1') },
];

const workArrangements: Option[] = [
    { value: 'remote', label: t('career_profile.work_arrangement.remote') },
    { value: 'hybrid', label: t('career_profile.work_arrangement.hybrid') },
    { value: 'on_site', label: t('career_profile.work_arrangement.on_site') },
    { value: 'any', label: t('career_profile.work_arrangement.any') },
];

const salaryPeriods: Option[] = [
    { value: 'year', label: t('career_profile.salary_period.year') },
    { value: 'month', label: t('career_profile.salary_period.month') },
];

const yesNo: Option[] = [
    { value: 'yes', label: t('career_profile.right_to_work_eu.yes') },
    { value: 'no', label: t('career_profile.right_to_work_eu.no') },
];

const name: FactField = {
    name: 'name',
    label: t('career_profile.field.name'),
    type: 'text',
    required: true,
};
const location: FactField = {
    name: 'location',
    label: t('career_profile.field.location'),
    type: 'text',
};
const text: FactField = {
    name: 'text',
    label: t('career_profile.field.text'),
    type: 'textarea',
    required: true,
    help: t('career_profile.help.text'),
};
const description: FactField = {
    name: 'description',
    label: t('career_profile.field.description'),
    type: 'textarea',
};
const start: FactField = {
    name: 'start',
    label: t('career_profile.field.start'),
    type: 'month',
};
const end: FactField = {
    name: 'end',
    label: t('career_profile.field.end'),
    type: 'month',
    help: t('career_profile.help.end'),
};
const url: FactField = {
    name: 'url',
    label: t('career_profile.field.url'),
    type: 'url',
    help: t('career_profile.help.url'),
};

/** The fields of each kind, as `CareerFactValidationRules` accepts them. */
export const factFields: Record<CareerFactKind, FactField[]> = {
    contact: [
        { ...name, autocomplete: 'name' },
        {
            name: 'email',
            label: t('career_profile.field.email'),
            type: 'email',
            required: true,
            autocomplete: 'email',
        },
        {
            name: 'phone',
            label: t('career_profile.field.phone'),
            type: 'tel',
            autocomplete: 'tel',
        },
        location,
    ],
    summary: [text],
    experience: [
        {
            name: 'role',
            label: t('career_profile.field.role'),
            type: 'text',
            required: true,
        },
        {
            name: 'role_en',
            label: t('career_profile.field.role_en'),
            type: 'text',
            help: t('career_profile.help.english'),
        },
        {
            name: 'employer',
            label: t('career_profile.field.employer'),
            type: 'text',
            required: true,
        },
        location,
        { ...start, required: true },
        end,
    ],
    achievement: [text],
    education: [
        {
            name: 'qualification',
            label: t('career_profile.field.qualification'),
            type: 'text',
            required: true,
        },
        {
            name: 'qualification_en',
            label: t('career_profile.field.qualification_en'),
            type: 'text',
            help: t('career_profile.help.english'),
        },
        {
            name: 'institution',
            label: t('career_profile.field.institution'),
            type: 'text',
            required: true,
        },
        start,
        end,
        description,
    ],
    skill: [name],
    language: [
        name,
        {
            name: 'level',
            label: t('career_profile.field.level'),
            type: 'select',
            required: true,
            options: levels,
        },
    ],
    certification: [
        name,
        {
            name: 'name_en',
            label: t('career_profile.field.name_en'),
            type: 'text',
            help: t('career_profile.help.english'),
        },
        {
            name: 'issuer',
            label: t('career_profile.field.issuer'),
            type: 'text',
        },
        {
            name: 'issued',
            label: t('career_profile.field.issued'),
            type: 'month',
        },
        {
            name: 'expires',
            label: t('career_profile.field.expires'),
            type: 'month',
        },
        url,
    ],
    project: [name, description, start, end, url],
    link: [
        {
            name: 'label',
            label: t('career_profile.field.label'),
            type: 'text',
            required: true,
        },
        { ...url, required: true },
    ],
    preferences: [
        {
            name: 'roles',
            label: t('career_profile.field.roles'),
            type: 'lines',
            help: t('career_profile.help.lines'),
        },
        {
            name: 'locations',
            label: t('career_profile.field.locations'),
            type: 'lines',
            help: t('career_profile.help.lines'),
        },
        {
            name: 'excluded_locations',
            label: t('career_profile.field.excluded_locations'),
            type: 'lines',
            help: t('career_profile.help.excluded_locations'),
        },
        {
            name: 'work_arrangement',
            label: t('career_profile.field.work_arrangement'),
            type: 'select',
            options: workArrangements,
        },
        {
            name: 'salary_amount',
            label: t('career_profile.field.salary_amount'),
            type: 'number',
        },
        {
            name: 'salary_period',
            label: t('career_profile.field.salary_period'),
            type: 'select',
            options: salaryPeriods,
        },
        {
            name: 'notice_period_days',
            label: t('career_profile.field.notice_period_days'),
            type: 'number',
        },
        {
            name: 'right_to_work_eu',
            label: t('career_profile.field.right_to_work_eu'),
            type: 'select',
            options: yesNo,
        },
    ],
};

/** What the form shows for a stored value. */
export function toFormValue(value: FactValue | undefined): string {
    if (Array.isArray(value)) {
        return value.join('\n');
    }

    if (typeof value === 'boolean') {
        return value ? 'yes' : 'no';
    }

    return value === null || value === undefined ? '' : String(value);
}

/** What the form sends for what the person typed. */
export function toPayload(
    kind: CareerFactKind,
    values: Record<string, string>,
): Record<string, FactValue> {
    return Object.fromEntries(
        factFields[kind].map((field) => {
            const value = (values[field.name] ?? '').trim();

            if (field.type === 'lines') {
                return [
                    field.name,
                    value
                        .split('\n')
                        .map((line) => line.trim())
                        .filter((line) => line !== ''),
                ];
            }

            if (field.options === yesNo && value !== '') {
                return [field.name, value === 'yes'];
            }

            return [field.name, value === '' ? null : value];
        }),
    );
}

/** Show a stored month, `2027-01`, as `01/2027`. */
export function formatMonth(month: string): string {
    return month.split('-').reverse().join('/');
}

/** The months of a fact, for example `01/2024 – atualmente`. */
export function formatPeriod(fact: Pick<CareerFact, 'data'>): string {
    const from = toFormValue(fact.data.start);
    const to = toFormValue(fact.data.end);

    if (from === '') {
        return to === ''
            ? ''
            : t('career_profile.until', { date: formatMonth(to) });
    }

    return `${formatMonth(from)} – ${to === '' ? t('career_profile.present') : formatMonth(to)}`;
}

/** The main line of a fact in a list, also used to name its buttons. */
export function factTitle(fact: Pick<CareerFact, 'data'>): string {
    const { role, qualification, name, label, text } = fact.data;

    return toFormValue(role ?? qualification ?? name ?? label ?? text);
}

/** The name for documents in English, when the person gave one. */
export function englishName(fact: Pick<CareerFact, 'data'>): string {
    const { role_en, qualification_en, name_en } = fact.data;

    return toFormValue(role_en ?? qualification_en ?? name_en);
}

/** The second line of a fact in a list. */
export function factDetails(fact: Pick<CareerFact, 'kind' | 'data'>): string {
    const { data } = fact;
    const parts: string[] = [];

    switch (fact.kind) {
        case 'experience':
            parts.push(
                toFormValue(data.employer),
                toFormValue(data.location),
                formatPeriod(fact),
            );
            break;
        case 'education':
            parts.push(toFormValue(data.institution), formatPeriod(fact));
            break;
        case 'project':
            parts.push(formatPeriod(fact));
            break;
        case 'language':
            parts.push(optionLabel(levels, data.level));
            break;
        case 'certification':
            parts.push(
                toFormValue(data.issuer),
                formatMonth(toFormValue(data.issued)),
                data.expires
                    ? t('career_profile.expires', {
                          date: formatMonth(toFormValue(data.expires)),
                      })
                    : '',
            );
            break;
    }

    return parts.filter((part) => part !== '').join(' · ');
}

/** The filled fields of a fact with their labels, for contact and preferences. */
export function factRows(
    fact: Pick<CareerFact, 'kind' | 'data'>,
): { label: string; value: string }[] {
    return factFields[fact.kind]
        .map((field) => ({
            label: field.label,
            value:
                field.type === 'lines'
                    ? toFormValue(fact.data[field.name]).replaceAll('\n', ', ')
                    : field.options
                      ? optionLabel(field.options, fact.data[field.name])
                      : toFormValue(fact.data[field.name]),
        }))
        .filter((row) => row.value !== '');
}

function optionLabel(options: Option[], value: FactValue | undefined): string {
    const wanted = toFormValue(value);

    return options.find((option) => option.value === wanted)?.label ?? '';
}
