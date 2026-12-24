<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { ApplicationState } from '@/lib/applications';
import { dayOf, formatDay } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { selectionText } from '@/lib/stats';
import type { StatsDimension, StatsMeasure, StatsPeriod } from '@/lib/stats';
import { dashboard } from '@/routes';
import { show } from '@/routes/applications';

defineProps<{
    period: StatsPeriod;
    measure: StatsMeasure;
    by: StatsDimension | null;
    group: string | null;
    /** The Monday it starts on. */
    week: string | null;
    /** The last sent first. */
    applications: {
        id: number;
        job_title: string;
        job_company: string;
        state: ApplicationState;
        sent_at: string;
        replied_at: string | null;
    }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.home'), href: dashboard() },
            { title: t('stats.title'), href: '#' },
        ],
    },
});
</script>

<template>
    <Head :title="t(`stats.measure.${measure}`)" />

    <div class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t(`stats.measure.${measure}`)"
            :description="selectionText({ period, measure, by, group, week })"
        />

        <p class="mb-3 text-sm" data-test="results-count">
            {{
                applications.length === 0
                    ? t('stats.results_empty')
                    : applications.length === 1
                      ? t('stats.results_one')
                      : t('stats.results_many', { count: applications.length })
            }}
        </p>
        <ul
            v-if="applications.length > 0"
            class="divide-y rounded-xl border text-sm"
        >
            <li
                v-for="application in applications"
                :key="application.id"
                class="relative space-y-1 p-3 wrap-anywhere hover:bg-accent/50"
                data-test="result"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        :href="show(application.id)"
                        class="font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                        >{{ application.job_title }}</Link
                    >
                    <Badge variant="secondary">{{
                        t(`applications.state.${application.state}`)
                    }}</Badge>
                </div>
                <p>{{ application.job_company }}</p>
                <p class="text-muted-foreground">
                    {{
                        t('stats.sent_on', {
                            day: formatDay(dayOf(application.sent_at)),
                        })
                    }}
                    <template v-if="application.replied_at">
                        ·
                        {{
                            t('stats.replied_on', {
                                day: formatDay(dayOf(application.replied_at)),
                            })
                        }}</template
                    >
                </p>
            </li>
        </ul>
        <Button as-child variant="outline" class="mt-6">
            <Link :href="dashboard({ query: { period } })">{{
                t('common.back')
            }}</Link>
        </Button>
    </div>
</template>
