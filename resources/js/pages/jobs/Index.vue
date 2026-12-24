<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import {
    Briefcase,
    Building2,
    ExternalLink,
    Gauge,
    Plus,
    Search,
    Sparkles,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import EmptyPage from '@/components/EmptyPage.vue';
import AssessDialog from '@/components/fit/AssessDialog.vue';
import FitBadge from '@/components/fit/FitBadge.vue';
import Heading from '@/components/Heading.vue';
import BatchDialog from '@/components/jobs/BatchDialog.vue';
import JobDialog from '@/components/jobs/JobDialog.vue';
import JobFilterForm from '@/components/jobs/JobFilterForm.vue';
import SavedSearches from '@/components/jobs/SavedSearches.vue';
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
import { formatPlace, formatSalary } from '@/lib/jobs';
import type { JobFilters, JobSource, ListedJob, SavedSearch } from '@/lib/jobs';
import { index as companies } from '@/routes/companies';
import { index, show } from '@/routes/jobs';
import { index as linkedInSearches } from '@/routes/linkedin-searches';

const props = defineProps<{
    jobs: ListedJob[];
    archived: boolean;
    archivedCount: number;
    sort: 'newest' | 'fit';
    filters: JobFilters;
    pagination: { total: number; page: number; pages: number };
    /** Whether there is any job, without filters. */
    hasJobs: boolean;
    /** Those the person has jobs from. */
    sources: JobSource[];
    searches: SavedSearch[];
    /** How many are new in each saved search. It comes after the page. */
    newJobs?: Record<number, number>;
    /** How many jobs can be chosen at once. */
    maxSelected: number;
    readiness: Readiness;
    ai: AiChoice;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.jobs'), href: index() }],
    },
});

const filtered = computed(() => Object.keys(props.filters).length > 0);
const adding = ref(false);
const assessing = ref(false);
const preparing = ref(false);
const selected = ref<number[]>([]);
const selectedJobs = computed(() =>
    props.jobs.filter((job) => selected.value.includes(job.id)),
);

const sorts = [
    { value: 'newest', label: t('jobs.sort_newest') },
    { value: 'fit', label: t('jobs.sort_fit') },
];
const sort = computed({
    get: () => props.sort as string,
    set: (value) => router.get(listUrl(props.archived, value)),
});

/** Another list goes back to the first page. */
function listUrl(
    archived: boolean,
    order: string = props.sort,
    page: number = 1,
    filters: object = props.filters,
): string {
    return index({
        query: {
            ...filters,
            archived: archived ? 1 : undefined,
            sort: order === 'fit' ? order : undefined,
            page: page > 1 ? page : undefined,
        },
    }).url;
}

function search(filters: object): void {
    router.get(
        listUrl(props.archived, props.sort, 1, filters),
        {},
        { preserveState: true, onSuccess: () => (selected.value = []) },
    );
}

function select(id: number, now: boolean): void {
    selected.value = now
        ? [...selected.value, id]
        : selected.value.filter((other) => other !== id);
}

const hasPage = (step: number) =>
    props.pagination.page + step >= 1 &&
    props.pagination.page + step <= props.pagination.pages;

const isWaiting = (job: ListedJob) =>
    job.fit_task !== null && isActive(job.fit_task);
const poll = usePoll(4000, { only: ['jobs'] }, { autoStart: false });
watch(
    () => props.jobs.some(isWaiting),
    (now) => (now ? poll.start() : poll.stop()),
    { immediate: true },
);

function summary(job: ListedJob): string {
    return [
        formatPlace(job),
        job.work_mode && t(`jobs.work_mode.${job.work_mode}`),
        formatSalary(job),
        t('jobs.added_on', { day: formatDay(dayOf(job.added_at)) }),
    ]
        .filter(Boolean)
        .join(' · ');
}

/** The other sites that have it, or the only one. */
const linked = (job: ListedJob) =>
    job.sources.filter((source) => source.url !== null);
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
    <BatchDialog
        v-model:open="preparing"
        :jobs="selectedJobs"
        :readiness="readiness"
        :ai="ai"
    />

    <EmptyPage
        v-if="!hasJobs"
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

        <SavedSearches
            :searches="searches"
            :filters="filters"
            :counts="newJobs"
        />

        <JobFilterForm
            :filters="filters"
            :sources="sources"
            :archived="archived"
            @search="search"
        />

        <div
            v-if="jobs.length > 0"
            class="mb-4 flex flex-wrap items-end justify-between gap-4"
        >
            <div class="grid w-44 gap-2">
                <Label for="jobs-sort">{{ t('jobs.sort') }}</Label>
                <OptionSelect id="jobs-sort" v-model="sort" :options="sorts" />
            </div>
            <div v-if="selected.length > 0" class="flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    data-test="assess-selected"
                    @click="assessing = true"
                >
                    <Gauge />
                    {{
                        t('jobs.fit.assess_selected', {
                            count: selected.length,
                        })
                    }}
                </Button>
                <Button data-test="prepare-selected" @click="preparing = true">
                    <Sparkles />
                    {{
                        t('batches.prepare_selected', {
                            count: selected.length,
                        })
                    }}
                </Button>
            </div>
            <p v-else class="text-sm text-muted-foreground">
                {{ t('jobs.fit.select_hint') }}
            </p>
        </div>
        <p
            v-if="jobs.length > 0"
            class="mb-2 text-sm text-muted-foreground"
            data-test="total"
        >
            {{
                pagination.total === 1
                    ? t('jobs.found_one')
                    : t('jobs.found', { count: pagination.total })
            }}
        </p>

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
                            selected.length >= maxSelected
                        "
                        :aria-label="t('jobs.fit.select', { title: job.title })"
                        @update:model-value="select(job.id, $event === true)"
                    />
                </label>
                <div class="min-w-0 flex-1">
                    <Link
                        :href="show(job.id)"
                        class="mr-2 font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                        >{{ job.title }}</Link
                    >
                    <Badge v-if="job.closed_at" variant="secondary">{{
                        t('jobs.closed')
                    }}</Badge>
                    <Badge v-else-if="job.expired" variant="secondary">{{
                        t('jobs.expired')
                    }}</Badge>
                    <Badge v-else-if="job.old" variant="outline">{{
                        t('jobs.old')
                    }}</Badge>
                    <p class="text-sm">{{ job.company }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ summary(job) }}
                    </p>
                    <p
                        class="mt-1 flex flex-wrap gap-x-3 text-sm"
                        data-test="sources"
                    >
                        <!-- Above the link that covers the row. -->
                        <a
                            v-for="source in linked(job)"
                            :key="source.id"
                            :href="source.url ?? undefined"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="relative z-10 inline-flex items-center gap-1 py-1 underline-offset-4 hover:underline"
                            :aria-label="
                                t('jobs.open_source', {
                                    title: job.title,
                                    source: t(`jobs.source.${source.source}`),
                                })
                            "
                        >
                            {{ t(`jobs.source.${source.source}`) }}
                            <ExternalLink class="size-3" aria-hidden="true" />
                        </a>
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
                    archived && !filtered
                        ? t('jobs.empty_archived_title')
                        : t('jobs.no_results_title')
                }}
            </p>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    archived && !filtered
                        ? t('jobs.empty_archived_description')
                        : t('jobs.no_results_description')
                }}
            </p>
        </div>

        <nav
            v-if="pagination.pages > 1"
            class="mt-4 flex items-center justify-between gap-2"
            :aria-label="t('jobs.pages')"
        >
            <Button
                v-for="step in [-1, 1]"
                :key="step"
                variant="outline"
                :class="step === 1 ? 'order-last' : ''"
                :disabled="!hasPage(step)"
                :as-child="hasPage(step)"
            >
                <Link
                    v-if="hasPage(step)"
                    :href="listUrl(archived, sort, pagination.page + step)"
                    >{{
                        step === 1 ? t('jobs.next') : t('jobs.previous')
                    }}</Link
                >
                <template v-else>{{
                    step === 1 ? t('jobs.next') : t('jobs.previous')
                }}</template>
            </Button>
            <span class="text-sm text-muted-foreground">{{
                t('jobs.page', {
                    page: pagination.page,
                    pages: pagination.pages,
                })
            }}</span>
        </nav>
    </div>
</template>
