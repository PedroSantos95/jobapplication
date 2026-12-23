<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { Briefcase, Building2, Gauge, Plus, Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import EmptyPage from '@/components/EmptyPage.vue';
import AssessDialog from '@/components/fit/AssessDialog.vue';
import FitBadge from '@/components/fit/FitBadge.vue';
import Heading from '@/components/Heading.vue';
import JobDialog from '@/components/jobs/JobDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { AiChoice } from '@/lib/ai';
import { stoppedReason } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { dayOf, formatDay } from '@/lib/dates';
import { isActive } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { formatPlace, isShared } from '@/lib/jobs';
import type { ListedJob } from '@/lib/jobs';
import { index as companies } from '@/routes/companies';
import { index, show } from '@/routes/jobs';
import { index as linkedInSearches } from '@/routes/linkedin-searches';

const props = defineProps<{
    jobs: ListedJob[];
    archived: boolean;
    archivedCount: number;
    sort: 'newest' | 'fit';
    /** How many jobs can be assessed at once. */
    maxAssessed: number;
    readiness: Readiness;
    ai: AiChoice;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.jobs'), href: index() }],
    },
});

const adding = ref(false);
const assessing = ref(false);
const selected = ref<number[]>([]);

const sorts = [
    { value: 'newest', label: t('jobs.sort_newest') },
    { value: 'fit', label: t('jobs.sort_fit') },
];
const sort = computed({
    get: () => props.sort as string,
    set: (value) => router.get(listUrl(props.archived, value)),
});

function listUrl(archived: boolean, order: string = props.sort): string {
    return index({
        query: {
            archived: archived ? 1 : undefined,
            sort: order === 'fit' ? order : undefined,
        },
    }).url;
}

function select(id: number, now: boolean): void {
    selected.value = now
        ? [...selected.value, id]
        : selected.value.filter((other) => other !== id);
}

const isWaiting = (job: ListedJob) =>
    job.fit_task !== null && isActive(job.fit_task);
const poll = usePoll(4000, {}, { autoStart: false });
watch(
    () => props.jobs.some(isWaiting),
    (now) => (now ? poll.start() : poll.stop()),
    { immediate: true },
);

function summary(job: ListedJob): string {
    return [
        formatPlace(job),
        job.work_mode && t(`jobs.work_mode.${job.work_mode}`),
        isShared(job.source) && t(`jobs.source.${job.source}`),
        t('jobs.added_on', { day: formatDay(dayOf(job.added_at)) }),
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>

<template>
    <Head :title="t('nav.jobs')" />

    <JobDialog v-model:open="adding" />
    <AssessDialog
        v-model:open="assessing"
        :jobs="selected"
        :readiness="readiness"
        :ai="ai"
        @asked="selected = []"
    />

    <EmptyPage
        v-if="jobs.length === 0 && !archived && archivedCount === 0"
        :title="t('nav.jobs')"
        :empty-title="t('jobs.empty_title')"
        :empty-description="t('jobs.empty_description')"
        :icon="Briefcase"
    >
        <div class="mt-4 flex flex-wrap justify-center gap-2">
            <Button @click="adding = true">
                <Plus />
                {{ t('jobs.add') }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="companies()">
                    <Building2 />
                    {{ t('companies.title') }}
                </Link>
            </Button>
            <Button
                v-if="$page.props.linkedInEnabled"
                variant="outline"
                as-child
            >
                <Link :href="linkedInSearches()">
                    <Search />
                    {{ t('linkedin_search.open') }}
                </Link>
            </Button>
        </div>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-x-4">
            <Heading :title="t('nav.jobs')" />
            <div class="mb-6 flex flex-wrap gap-2">
                <Button variant="outline" as-child>
                    <Link :href="companies()">
                        <Building2 />
                        {{ t('companies.title') }}
                    </Link>
                </Button>
                <Button
                    v-if="$page.props.linkedInEnabled"
                    variant="outline"
                    as-child
                >
                    <Link :href="linkedInSearches()">
                        <Search />
                        {{ t('linkedin_search.open') }}
                    </Link>
                </Button>
                <Button @click="adding = true">
                    <Plus />
                    {{ t('jobs.add') }}
                </Button>
            </div>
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
                    :href="listUrl(false)"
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
                    :href="listUrl(true)"
                    :aria-current="archived ? 'page' : undefined"
                    >{{
                        t('jobs.archived_tab', { count: archivedCount })
                    }}</Link
                >
            </Button>
        </nav>

        <div
            v-if="jobs.length > 0"
            class="mb-4 flex flex-wrap items-end justify-between gap-4"
        >
            <div class="grid w-44 gap-2">
                <Label for="jobs-sort">{{ t('jobs.sort') }}</Label>
                <OptionSelect id="jobs-sort" v-model="sort" :options="sorts" />
            </div>
            <Button
                v-if="selected.length > 0"
                data-test="assess-selected"
                @click="assessing = true"
            >
                <Gauge />
                {{ t('jobs.fit.assess_selected', { count: selected.length }) }}
            </Button>
            <p v-else class="text-sm text-muted-foreground">
                {{ t('jobs.fit.select_hint') }}
            </p>
        </div>

        <ul v-if="jobs.length > 0" class="divide-y rounded-xl border">
            <li
                v-for="job in jobs"
                :key="job.id"
                class="relative flex gap-3 p-4 wrap-anywhere hover:bg-accent/50"
                data-test="job"
            >
                <!-- Above the link that covers the row, with room for a finger. -->
                <label class="relative z-10 -m-3 self-start p-3">
                    <Checkbox
                        class="mt-1"
                        :model-value="selected.includes(job.id)"
                        :disabled="
                            !selected.includes(job.id) &&
                            selected.length >= maxAssessed
                        "
                        :aria-label="t('jobs.fit.select', { title: job.title })"
                        @update:model-value="select(job.id, $event === true)"
                    />
                </label>
                <div class="min-w-0 flex-1">
                    <Link
                        :href="show(job.id)"
                        class="font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                        >{{ job.title }}</Link
                    >
                    <Badge
                        v-if="job.closed_at"
                        variant="secondary"
                        class="ml-2"
                        >{{ t('jobs.closed') }}</Badge
                    >
                    <p class="text-sm">{{ job.company }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ summary(job) }}
                    </p>
                    <div
                        v-if="job.fit || job.fit_task"
                        class="mt-2 flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
                    >
                        <FitBadge v-if="job.fit" :fit="job.fit" />
                        <span
                            v-if="isWaiting(job)"
                            class="flex items-center gap-1"
                            data-test="fit-waiting"
                        >
                            <Spinner />
                            {{ t('jobs.fit.waiting') }}
                        </span>
                        <span v-else-if="stoppedReason(job.fit_task)">{{
                            t('jobs.fit.failed')
                        }}</span>
                    </div>
                </div>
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
