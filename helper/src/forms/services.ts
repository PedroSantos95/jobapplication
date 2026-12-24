import type { Layout } from './fields.ts';

/** A service that hosts the application forms of many companies. */
export type FormService = {
    name: 'greenhouse' | 'lever' | 'ashby';
    hosts: string[];

    /** What names the job in the address of its page, or null. */
    jobOf: (url: URL) => string | null;

    /** The page with the form of that job. */
    formPage: (url: URL) => URL;

    /** Selector of the form. */
    form: string;
    layout: Layout | null;
};

const UUID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
const JOB = new RegExp(`^(/[^/]+/(${UUID}))(?:/|$)`, 'i');

/**
 * Lever and Ashby name a job in the same way, and show its form in a page
 * under the one of the advert.
 */
function under(page: string): Pick<FormService, 'jobOf' | 'formPage'> {
    return {
        jobOf: ({ pathname }) => JOB.exec(pathname)?.[2]?.toLowerCase() ?? null,
        formPage: (url) => {
            const form = new URL(url);
            form.pathname = `${JOB.exec(url.pathname)?.[1] ?? ''}/${page}`;

            return form;
        },
    };
}

/*
 * How the forms of each service look. Written without opening any of them, so
 * check them in the first real form.
 */
export const formServices: FormService[] = [
    {
        name: 'greenhouse',
        hosts: [
            'boards.greenhouse.io',
            'job-boards.greenhouse.io',
            'boards.eu.greenhouse.io',
            'job-boards.eu.greenhouse.io',
        ],
        jobOf: ({ pathname, searchParams }) =>
            /\/jobs\/(\d+)/.exec(pathname)?.[1] ??
            (/^\/embed\/job_app\/?$/.test(pathname)
                ? searchParams.get('token')
                : null),
        formPage: (url) => url,
        form: '#application-form, #application_form',
        layout: null,
    },
    {
        name: 'lever',
        hosts: ['jobs.lever.co', 'jobs.eu.lever.co'],
        ...under('apply'),
        form: '#application-form',
        layout: { entry: '.application-question', label: '.application-label' },
    },
    {
        name: 'ashby',
        hosts: ['jobs.ashbyhq.com'],
        ...under('application'),
        form: '.ashby-application-form-container',
        layout: {
            entry: '[class*="_fieldEntry_"]',
            label: 'label',
            required: 'label[class*="_required_"]',
        },
    },
];
