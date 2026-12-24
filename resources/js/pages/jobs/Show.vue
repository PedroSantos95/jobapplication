<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    CircleOff,
    ClipboardList,
    Clock,
    ExternalLink,
    Sparkles,
    Split,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    archive,
    restore,
    separate,
    unite,
} from '@/actions/App/Http/Controllers/JobPostingController';
import PrepareDialog from '@/components/applications/PrepareDialog.vue';
import FitReport from '@/components/fit/FitReport.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import type { AiChoice, TaskAi } from '@/lib/ai';
import type { DraftLanguage, Readiness } from '@/lib/applications';
import { dayOf, formatDay } from '@/lib/dates';
import type { JobFit } from '@/lib/fit';
import type { HelperTask } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { formatPlace, formatSalary, siteOf } from '@/lib/jobs';
import type { Job } from '@/lib/jobs';
import { show as showApplication, store } from '@/routes/applications';
import { index, show } from '@/routes/jobs';

const props = defineProps<{
    job: Job;
    applicationId: number | null;
    fit: JobFit | null;
    fitTask: (Pick<HelperTask, 'id' | 'state' | 'error_code'> & TaskAi) | null;
    readiness: Readiness;
    ai: AiChoice;
    advertLanguage: DraftLanguage;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.jobs'), href: index() }],
    },
});

const processing = ref(false);
const preparing = ref(false);

const day = (instant: string | null) => instant && formatDay(dayOf(instant));

const rows = computed(() => {
    const { job } = props;

    return [
        { label: t('jobs.field.location'), value: formatPlace(job) },
        {
            label: t('jobs.field.work_mode'),
            value: job.work_mode && t(`jobs.work_mode.${job.work_mode}`),
        },
        {
            label: t('jobs.field.contract_type'),
            value:
                job.contract_type &&
                t(`jobs.contract_type.${job.contract_type}`),
        },
        { label: t('jobs.field.salary'), value: formatSalary(job) },
        { label: t('jobs.field.published_at'), value: day(job.published_at) },
        { label: t('jobs.field.expires_at'), value: day(job.expires_at) },
        {
            label: t('jobs.field.source'),
            value: t(`jobs.source.${job.source}`),
        },
        {
            label: t('jobs.field.easy_apply'),
            value:
                job.easy_apply !== null &&
                t(job.easy_apply ? 'common.yes' : 'common.no'),
        },
        { label: t('jobs.field.added_at'), value: day(job.added_at) },
    ].filter((row) => row.value);
});

function toggleArchived(): void {
    change((props.job.archived_at ? restore : archive)(props.job.id));
}

function change(action: { url: string; method: 'post' | 'patch' | 'delete' }) {
    router.visit(action.url, {
        method: action.method,
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
    });
}
</script>

<template>
    <Head :title="job.title" />

    <div class="w-full max-w-3xl px-4 py-6 wrap-anywhere">
        <Heading :title="job.title" :description="job.company" />

        <Alert v-if="job.archived_at" class="mb-6">
            <Archive />
            <AlertDescription class="text-foreground">{{
                t('jobs.archived_notice', { day: day(job.archived_at) ?? '' })
            }}</AlertDescription>
        </Alert>

        <Alert v-if="job.closed_at" class="mb-6">
            <CircleOff />
            <AlertDescription class="text-foreground">{{
                t('jobs.closed_notice', {
                    source: t(`jobs.source.${job.source}`),
                    day: day(job.closed_at) ?? '',
                })
            }}</AlertDescription>
        </Alert>

        <Alert v-if="!job.closed_at && job.expired" class="mb-6">
            <CircleOff />
            <AlertDescription class="text-foreground">{{
                t('jobs.expired_notice', { day: day(job.expires_at) ?? '' })
            }}</AlertDescription>
        </Alert>

        <Alert v-if="job.old" class="mb-6" data-test="old">
            <Clock />
            <AlertDescription class="text-foreground">{{
                t('jobs.old_notice')
            }}</AlertDescription>
        </Alert>

        <Alert v-if="job.separated" class="mb-6">
            <Split />
            <AlertDescription class="text-foreground">
                <p>{{ t('jobs.same.separated_notice') }}</p>
                <Button
                    variant="outline"
                    size="sm"
                    class="mt-2"
                    :disabled="processing"
                    data-test="unite"
                    @click="change(unite(job.id))"
                    >{{ t('jobs.same.unite') }}</Button
                >
            </AlertDescription>
        </Alert>

        <div class="mb-6 flex flex-wrap gap-2">
            <Button v-if="applicationId !== null" as-child>
                <Link :href="showApplication(applicationId)">
                    <ClipboardList />
                    {{ t('applications.open') }}
                </Link>
            </Button>
            <Button v-else @click="preparing = true">
                <Sparkles />
                {{ t('applications.prepare') }}
            </Button>
            <Button v-if="job.url" variant="outline" as-child>
                <a
                    :href="job.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    data-test="job-link"
                >
                    <ExternalLink />
                    {{ t('jobs.field.original_url') }}
                    <span class="text-muted-foreground">{{
                        siteOf(job.url)
                    }}</span>
                </a>
            </Button>
            <Button
                variant="outline"
                :disabled="processing"
                @click="toggleArchived"
            >
                <ArchiveRestore v-if="job.archived_at" />
                <Archive v-else />
                {{ job.archived_at ? t('jobs.restore') : t('jobs.archive') }}
            </Button>
        </div>

        <section
            v-if="job.same.length > 0"
            class="mb-6 rounded-xl border p-4"
            aria-labelledby="job-same"
            data-test="same"
        >
            <h3 id="job-same" class="font-medium">
                {{ t('jobs.same.title') }}
            </h3>
            <p class="mt-1 text-sm text-muted-foreground">
                {{ t('jobs.same.description') }}
            </p>
            <ul class="mt-3 divide-y">
                <li
                    v-for="other in job.same"
                    :key="other.id"
                    class="flex flex-wrap items-center justify-between gap-2 py-3 last:pb-0"
                >
                    <div class="min-w-0">
                        <a
                            v-if="other.url"
                            :href="other.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 text-sm font-medium underline-offset-4 hover:underline"
                        >
                            {{ t(`jobs.source.${other.source}`) }}
                            <ExternalLink class="size-3" aria-hidden="true" />
                            <span class="font-normal text-muted-foreground">{{
                                siteOf(other.url)
                            }}</span>
                        </a>
                        <span v-else class="text-sm font-medium">{{
                            t(`jobs.source.${other.source}`)
                        }}</span>
                        <p class="text-sm text-muted-foreground">
                            {{ other.title }}
                            <template v-if="other.closed_at">
                                · {{ t('jobs.closed') }}</template
                            >
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" as-child>
                            <Link :href="show(other.id)">{{
                                t('jobs.same.view')
                            }}</Link>
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            :disabled="processing"
                            data-test="separate"
                            @click="change(separate(other.id))"
                            >{{ t('jobs.same.separate') }}</Button
                        >
                    </div>
                </li>
            </ul>
        </section>

        <PrepareDialog
            v-if="applicationId === null"
            v-model:open="preparing"
            :title="t('applications.prepare')"
            :description="t('applications.prepare_description')"
            :url="store(job.id).url"
            :language="advertLanguage"
            :readiness="readiness"
            :ai="ai"
        />

        <FitReport
            :job="job"
            :fit="fit"
            :task="fitTask"
            :readiness="readiness"
            :ai="ai"
        />

        <section class="mt-8 border-t pt-6" aria-labelledby="job-details">
            <h3 id="job-details" class="mb-3 font-medium">
                {{ t('jobs.details') }}
            </h3>
            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                <div v-for="row in rows" :key="row.label">
                    <dt class="text-xs text-muted-foreground">
                        {{ row.label }}
                    </dt>
                    <dd class="text-sm">{{ row.value }}</dd>
                </div>
            </dl>
        </section>

        <section class="mt-8 border-t pt-6" aria-labelledby="job-description">
            <h3 id="job-description" class="mb-3 font-medium">
                {{ t('jobs.description') }}
            </h3>
            <!-- Untrusted text: only ever shown escaped. -->
            <p
                class="text-sm leading-relaxed whitespace-pre-line"
                data-test="job-description"
            >
                {{ job.description }}
            </p>
        </section>
    </div>
</template>
