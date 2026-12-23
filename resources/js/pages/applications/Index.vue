<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import type { ApplicationSummary } from '@/lib/applications';
import { dayOf, formatDay } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { index, show } from '@/routes/applications';

defineProps<{ applications: ApplicationSummary[] }>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});
</script>

<template>
    <Head :title="t('nav.applications')" />

    <EmptyPage
        v-if="applications.length === 0"
        :title="t('nav.applications')"
        :empty-title="t('applications.empty_title')"
        :empty-description="t('applications.empty_description')"
        :icon="ClipboardList"
    />

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <Heading :title="t('nav.applications')" />

        <ul class="divide-y rounded-xl border">
            <li
                v-for="application in applications"
                :key="application.id"
                class="relative p-4 wrap-anywhere hover:bg-accent/50"
                data-test="application"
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
                <p class="text-sm">{{ application.job_company }}</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{
                        t('applications.created_on', {
                            day: formatDay(dayOf(application.created_at)),
                        })
                    }}
                </p>
            </li>
        </ul>
    </div>
</template>
