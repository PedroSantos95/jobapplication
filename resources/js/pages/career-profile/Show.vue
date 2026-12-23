<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, FileUp } from '@lucide/vue';
import { computed } from 'vue';
import FactList from '@/components/career-profile/FactList.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import type {
    CareerFact,
    CareerFactKind,
    MissingItem,
} from '@/lib/careerFacts';
import { t } from '@/lib/i18n';
import { show as showImport } from '@/routes/career-imports';
import { show } from '@/routes/career-profile';

const props = defineProps<{
    facts: CareerFact[];
    missing: MissingItem[];
    /** Whether a CV is still being dealt with. */
    importing: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.career_profile'), href: show() }],
    },
});

const sections: CareerFactKind[] = [
    'contact',
    'summary',
    'experience',
    'education',
    'skill',
    'language',
    'certification',
    'project',
    'link',
    'preferences',
];

const sectionOf: Record<MissingItem, CareerFactKind> = {
    contact: 'contact',
    summary: 'summary',
    background: 'experience',
    achievements: 'experience',
    skills: 'skill',
};

const hasUnconfirmed = computed(() =>
    props.facts.some((fact) => !fact.confirmed),
);
</script>

<template>
    <Head :title="t('nav.career_profile')" />

    <div class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('nav.career_profile')"
            :description="t('career_profile.description')"
        />

        <Button class="mb-6" variant="outline" as-child>
            <Link :href="showImport()">
                <FileUp />
                {{
                    importing
                        ? t('career_import.resume')
                        : t('career_import.open')
                }}
            </Link>
        </Button>

        <Alert data-test="career-profile-status">
            <template v-if="missing.length > 0">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('career_profile.missing_title')
                }}</AlertTitle>
                <AlertDescription>
                    <ul class="list-disc space-y-1 pl-4">
                        <li v-for="item in missing" :key="item">
                            <a
                                :href="`#${sectionOf[item]}`"
                                class="underline underline-offset-4"
                                >{{ t(`career_profile.missing.${item}`) }}</a
                            >
                        </li>
                    </ul>
                </AlertDescription>
            </template>
            <template v-else>
                <CircleCheck />
                <AlertTitle>{{ t('career_profile.ready_title') }}</AlertTitle>
                <AlertDescription>{{
                    t('career_profile.ready_description')
                }}</AlertDescription>
            </template>
        </Alert>
        <p v-if="hasUnconfirmed" class="mt-3 text-sm text-muted-foreground">
            {{ t('career_profile.unconfirmed_notice') }}
        </p>

        <section
            v-for="kind in sections"
            :id="kind"
            :key="kind"
            class="mt-8 scroll-mt-4 space-y-3 border-t pt-6"
            :aria-labelledby="`${kind}-title`"
        >
            <h3 :id="`${kind}-title`" class="font-medium">
                {{ t(`career_profile.section.${kind}`) }}
            </h3>
            <FactList :kind="kind" :facts="facts" />
        </section>
    </div>
</template>
