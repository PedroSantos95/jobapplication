<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Briefcase, Plus } from '@lucide/vue';
import { ref } from 'vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import JobDialog from '@/components/jobs/JobDialog.vue';
import { Button } from '@/components/ui/button';
import { dayOf, formatDay } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { formatPlace } from '@/lib/jobs';
import type { JobSummary } from '@/lib/jobs';
import { index, show } from '@/routes/jobs';

defineProps<{
    jobs: JobSummary[];
    archived: boolean;
    archivedCount: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.jobs'), href: index() }],
    },
});

const adding = ref(false);

function summary(job: JobSummary): string {
    return [
        formatPlace(job),
        job.work_mode && t(`jobs.work_mode.${job.work_mode}`),
        t('jobs.added_on', { day: formatDay(dayOf(job.added_at)) }),
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>

<template>
    <Head :title="t('nav.jobs')" />

    <JobDialog v-model:open="adding" />

    <EmptyPage
        v-if="jobs.length === 0 && !archived && archivedCount === 0"
        :title="t('nav.jobs')"
        :empty-title="t('jobs.empty_title')"
        :empty-description="t('jobs.empty_description')"
        :icon="Briefcase"
    >
        <Button class="mt-4" @click="adding = true">
            <Plus />
            {{ t('jobs.add') }}
        </Button>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <div class="flex items-start justify-between gap-4">
            <Heading :title="t('nav.jobs')" />
            <Button @click="adding = true">
                <Plus />
                {{ t('jobs.add') }}
            </Button>
        </div>

        <nav
            v-if="archived || archivedCount > 0"
            class="mb-4 flex gap-2"
            :aria-label="t('jobs.list')"
        >
            <Button
                :variant="archived ? 'ghost' : 'secondary'"
                size="sm"
                as-child
            >
                <Link
                    :href="index()"
                    :aria-current="archived ? undefined : 'page'"
                    >{{ t('jobs.active') }}</Link
                >
            </Button>
            <Button
                :variant="archived ? 'secondary' : 'ghost'"
                size="sm"
                as-child
            >
                <Link
                    :href="index({ query: { archived: 1 } })"
                    :aria-current="archived ? 'page' : undefined"
                    >{{
                        t('jobs.archived_tab', { count: archivedCount })
                    }}</Link
                >
            </Button>
        </nav>

        <ul v-if="jobs.length > 0" class="divide-y rounded-xl border">
            <li
                v-for="job in jobs"
                :key="job.id"
                class="relative p-4 wrap-anywhere hover:bg-accent/50"
                data-test="job"
            >
                <Link
                    :href="show(job.id)"
                    class="font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                    >{{ job.title }}</Link
                >
                <p class="text-sm">{{ job.company }}</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ summary(job) }}
                </p>
            </li>
        </ul>
        <div v-else class="rounded-xl border p-8 text-center">
            <p class="font-medium">
                {{
                    archived
                        ? t('jobs.empty_archived_title')
                        : t('jobs.empty_title')
                }}
            </p>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    archived
                        ? t('jobs.empty_archived_description')
                        : t('jobs.empty_description')
                }}
            </p>
        </div>
    </div>
</template>
