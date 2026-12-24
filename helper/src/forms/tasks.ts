import type { BrowserTasks } from '../browser/tasks.ts';
import { fillForm, siteOf } from './fill.ts';
import { formServices } from './services.ts';
import type { FormService } from './services.ts';

export type FormSites = {
    services: FormService[];

    /** How long a form may take to appear. */
    pageMs: number;
    lookEveryMs: number;

    /** How long a page may take to read a CV and write in the form itself. */
    readsFileMs: number;

    /** A page this long without changes is done. */
    stillMs: number;

    /** How much longer one that is still loading or changing gets. */
    lateMs: number;
};

export const formSites: FormSites = {
    services: formServices,
    pageMs: 15_000,
    lookEveryMs: 500,
    readsFileMs: 4_000,
    stillMs: 1_500,
    lateMs: 15_000,
};

/** Tests give it local pages that imitate the services. */
export function formTasks(sites = formSites): BrowserTasks {
    return {
        fill_form: {
            1: {
                profile: 'general',
                hosts: (input) => siteOf(input, sites).hosts,
                // Forms often have a button to apply with LinkedIn.
                never: ['linkedin.com', 'lnkd.in'],
                run: (input, work) => fillForm(input, work, sites),
            },
        },
    };
}
