import { t } from './i18n.ts';

/** As `FormFacts` gives it. Null is what the person did not say. */
export type FormFacts = {
    contact: Record<'name' | 'email' | 'phone' | 'location', string | null>;
    links: { label: string; url: string }[];
    preferences: {
        /** Gross, in euros. */
        salary_amount: number | null;
        salary_period: 'year' | 'month' | null;
        notice_period_days: number | null;
        right_to_work_eu: boolean | null;
    };
};

/** What to copy, exactly as it is shown. */
export type FactRow = { label: string; value: string | null };

export function factRows({
    contact,
    links,
    preferences: { salary_amount, salary_period, notice_period_days },
}: FormFacts): FactRow[] {
    return [
        // Those the CV left out stay out.
        ...(['name', 'email', 'phone', 'location'] as const)
            .filter((field) => contact[field])
            .map((field) => ({
                label: t(`career_profile.field.${field}`),
                value: contact[field],
            })),
        ...links.map(({ label, url }) => ({ label, value: url })),
        {
            label: t('career_profile.field.notice_period_days'),
            value: notice_period_days?.toString() ?? null,
        },
        {
            label: t(
                salary_amount === null || salary_period === null
                    ? 'career_profile.field.salary_amount'
                    : `kit.salary.${salary_period}`,
            ),
            value: salary_amount?.toString() ?? null,
        },
    ];
}
