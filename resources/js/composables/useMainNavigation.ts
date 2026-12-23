import {
    Briefcase,
    ClipboardList,
    House,
    Settings,
    UserRound,
} from '@lucide/vue';
import { t } from '@/lib/i18n';
import { dashboard } from '@/routes';
import { index as applications } from '@/routes/applications';
import { show as careerProfile } from '@/routes/career-profile';
import { index as jobs } from '@/routes/jobs';
import { index as settings } from '@/routes/settings';
import type { NavItem } from '@/types';

/** The main entries, in the sidebar and in the bottom bar on phones. */
export function useMainNavigation(): NavItem[] {
    return [
        { title: t('nav.home'), href: dashboard(), icon: House },
        { title: t('nav.jobs'), href: jobs(), icon: Briefcase },
        {
            title: t('nav.applications'),
            href: applications(),
            icon: ClipboardList,
        },
        {
            title: t('nav.career_profile'),
            href: careerProfile(),
            icon: UserRound,
        },
        { title: t('nav.settings'), href: settings(), icon: Settings },
    ];
}
