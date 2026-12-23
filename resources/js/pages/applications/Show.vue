<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { Briefcase, CircleAlert, RotateCcw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import DraftChecks from '@/components/applications/DraftChecks.vue';
import DraftCv from '@/components/applications/DraftCv.vue';
import DraftMessage from '@/components/applications/DraftMessage.vue';
import PrepareDialog from '@/components/applications/PrepareDialog.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { stoppedReason } from '@/lib/applications';
import type {
    Application,
    Draft,
    DraftVersion,
    Readiness,
} from '@/lib/applications';
import { formatMoment } from '@/lib/dates';
import { isActive } from '@/lib/helperTasks';
import type { HelperTask } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { again, index, show } from '@/routes/applications';
import { show as showJob } from '@/routes/jobs';

const props = defineProps<{
    application: Application;
    task: Pick<HelperTask, 'state' | 'error_code'> | null;
    versions: DraftVersion[];
    draft: Draft | null;
    readiness: Readiness;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});

const asking = ref(false);
const working = computed(() => props.task !== null && isActive(props.task));
const stopped = computed(() => stoppedReason(props.task));

const poll = usePoll(4000, {}, { autoStart: false });
watch(working, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});
</script>

<template>
    <Head :title="application.job_title" />

    <div class="w-full max-w-3xl px-4 py-6 wrap-anywhere">
        <Heading
            :title="application.job_title"
            :description="application.job_company"
        />

        <div class="mb-6 flex flex-wrap items-center gap-2">
            <Badge variant="secondary">{{
                t(`applications.state.${application.state}`)
            }}</Badge>
            <Button
                v-if="application.job_posting_id !== null"
                variant="outline"
                as-child
            >
                <Link :href="showJob(application.job_posting_id)">
                    <Briefcase />
                    {{ t('applications.view_job') }}
                </Link>
            </Button>
            <Button v-if="!working" variant="outline" @click="asking = true">
                <RotateCcw />
                {{ t('applications.again') }}
            </Button>
        </div>

        <PrepareDialog
            v-model:open="asking"
            :title="t('applications.again')"
            :description="t('applications.again_description')"
            :url="again(application.id).url"
            :language="application.language"
            :readiness="readiness"
        />

        <div aria-live="polite">
            <Alert v-if="working" class="mb-6" data-test="working">
                <Spinner />
                <AlertDescription class="text-foreground">
                    <p>
                        {{
                            task?.state === 'running'
                                ? t('applications.task_running')
                                : t('applications.task_queued')
                        }}
                    </p>
                    <p
                        v-if="
                            task?.state === 'queued' &&
                            readiness.helper !== 'ready'
                        "
                    >
                        {{ t('applications.helper_away') }}
                    </p>
                </AlertDescription>
            </Alert>
            <Alert v-else-if="stopped" class="mb-6" data-test="stopped">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('applications.task_stopped')
                }}</AlertTitle>
                <AlertDescription>{{ stopped }}</AlertDescription>
            </Alert>
        </div>

        <nav
            v-if="versions.length > 1"
            class="mb-6 flex flex-wrap gap-2"
            :aria-label="t('applications.versions')"
        >
            <Button
                v-for="item in versions"
                :key="item.version"
                :variant="
                    item.version === draft?.version ? 'secondary' : 'ghost'
                "
                size="sm"
                class="h-auto flex-col items-start gap-0 py-1.5"
                as-child
            >
                <Link
                    :href="
                        show(application.id, {
                            query: { version: item.version },
                        })
                    "
                    :aria-current="
                        item.version === draft?.version ? 'page' : undefined
                    "
                >
                    <span>{{
                        t('applications.version', { version: item.version })
                    }}</span>
                    <span class="text-xs font-normal text-muted-foreground">{{
                        t('applications.version_details', {
                            language: t(
                                `applications.language.${item.language}`,
                            ),
                            time: formatMoment(item.created_at),
                        })
                    }}</span>
                </Link>
            </Button>
        </nav>

        <template v-if="draft">
            <DraftChecks
                :missing-requirements="draft.content.missing_requirements"
                :checks="draft.checks"
            />

            <section class="mt-8 border-t pt-6" aria-labelledby="draft-cv">
                <h3 id="draft-cv" class="mb-4 text-base font-medium">
                    {{ t('applications.part.cv') }}
                </h3>
                <DraftCv :cv="draft.content.cv" data-test="draft-cv" />
            </section>

            <section class="mt-8 border-t pt-6" aria-labelledby="draft-letter">
                <h3 id="draft-letter" class="mb-4 text-base font-medium">
                    {{ t('applications.part.letter') }}
                </h3>
                <DraftMessage
                    :message="draft.content.letter"
                    data-test="draft-letter"
                />
            </section>

            <section class="mt-8 border-t pt-6" aria-labelledby="draft-email">
                <h3 id="draft-email" class="mb-4 text-base font-medium">
                    {{ t('applications.part.email') }}
                </h3>
                <p class="mb-4 text-sm">
                    <span class="text-muted-foreground"
                        >{{ t('applications.subject') }}:</span
                    >
                    {{ draft.content.email.subject }}
                </p>
                <DraftMessage
                    :message="draft.content.email"
                    data-test="draft-email"
                />
            </section>
        </template>
    </div>
</template>
