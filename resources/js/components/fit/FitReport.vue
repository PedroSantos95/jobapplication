<script setup lang="ts">
import { usePoll } from '@inertiajs/vue3';
import { Check, CircleAlert, Gauge, TriangleAlert } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AssessDialog from '@/components/fit/AssessDialog.vue';
import FitBadge from '@/components/fit/FitBadge.vue';
import TaskAiChange from '@/components/TaskAiChange.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { AiChoice, TaskAi } from '@/lib/ai';
import { stoppedReason } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { formatMoment } from '@/lib/dates';
import {
    citedFact,
    conflictText,
    matches,
    missing,
    toConfirm,
} from '@/lib/fit';
import type { JobFit } from '@/lib/fit';
import { isActive } from '@/lib/helperTasks';
import type { HelperTask } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import type { Job } from '@/lib/jobs';

const props = defineProps<{
    job: Job;
    fit: JobFit | null;
    /** The newest request, while it has no answer. */
    task: (Pick<HelperTask, 'id' | 'state' | 'error_code'> & TaskAi) | null;
    readiness: Readiness;
    ai: AiChoice;
}>();

const asking = ref(false);
const working = computed(() => props.task !== null && isActive(props.task));
const stopped = computed(() => stoppedReason(props.task));
const lists = computed(
    () =>
        props.fit && {
            matches: matches(props.fit),
            missing: missing(props.fit),
            confirm: toConfirm(props.fit, props.job),
        },
);

const poll = usePoll(4000, {}, { autoStart: false });
watch(working, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});
</script>

<template>
    <section class="border-t pt-6" aria-labelledby="job-fit">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h3 id="job-fit" class="font-medium">{{ t('jobs.fit.title') }}</h3>
            <Button
                v-if="!working"
                variant="outline"
                size="sm"
                data-test="ask-fit"
                @click="asking = true"
            >
                <Gauge />
                {{ fit ? t('jobs.fit.again') : t('jobs.fit.assess') }}
            </Button>
        </div>

        <AssessDialog
            v-model:open="asking"
            :jobs="[job.id]"
            :readiness="readiness"
            :ai="ai"
        />

        <div aria-live="polite">
            <Alert v-if="working" class="mb-4" data-test="working">
                <Spinner />
                <AlertDescription class="text-foreground">
                    <p>
                        {{
                            task?.state === 'running'
                                ? t('jobs.fit.running')
                                : t('jobs.fit.queued')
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
                    <TaskAiChange v-if="task" :task="task" />
                </AlertDescription>
            </Alert>
            <Alert v-else-if="stopped" class="mb-4" data-test="stopped">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('jobs.fit.stopped')
                }}</AlertTitle>
                <AlertDescription>
                    <p>{{ stopped }}</p>
                    <TaskAiChange v-if="task" :task="task" />
                </AlertDescription>
            </Alert>
        </div>

        <div v-if="fit && lists" class="space-y-6 text-sm">
            <Alert
                v-if="fit.conflicts.length > 0"
                variant="destructive"
                data-test="conflicts"
            >
                <TriangleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('jobs.fit.conflicts')
                }}</AlertTitle>
                <AlertDescription>
                    <ul class="list-disc space-y-1 pl-4">
                        <li
                            v-for="conflict in fit.conflicts"
                            :key="conflict.code"
                        >
                            {{ conflictText(conflict, job) }}
                        </li>
                    </ul>
                </AlertDescription>
            </Alert>

            <div class="space-y-2">
                <FitBadge :fit="fit" />
                <p v-if="fit.score === null">
                    {{ t('jobs.fit.no_score_help') }}
                </p>
                <p v-if="fit.outdated">{{ t('jobs.fit.outdated_help') }}</p>
                <p class="text-muted-foreground">
                    {{
                        t('jobs.fit.assessed_at', {
                            time: formatMoment(fit.assessed_at),
                        })
                    }}
                    {{ t('jobs.fit.advice') }}
                </p>
            </div>

            <div v-if="fit.score !== null" data-test="matches">
                <h4 class="mb-2 font-medium">{{ t('jobs.fit.matches') }}</h4>
                <p v-if="lists.matches.length === 0">
                    {{ t('jobs.fit.no_matches') }}
                </p>
                <ul v-else class="space-y-3">
                    <li
                        v-for="(item, position) in lists.matches"
                        :key="position"
                        class="border-l-2 pl-3"
                    >
                        <p class="flex flex-wrap items-center gap-2">
                            {{ item.text }}
                            <Badge
                                v-if="item.status === 'partial'"
                                variant="outline"
                                >{{ t('jobs.fit.partial') }}</Badge
                            >
                            <Badge
                                v-if="item.importance === 'preferred'"
                                variant="secondary"
                                >{{ t('jobs.fit.preferred') }}</Badge
                            >
                        </p>
                        <p class="text-muted-foreground">
                            {{
                                t('jobs.fit.in_advert', {
                                    quote: item.quote ?? '',
                                })
                            }}
                        </p>
                        <p class="sr-only">{{ t('jobs.fit.in_profile') }}</p>
                        <ul>
                            <li
                                v-for="id in item.fact_ids"
                                :key="id"
                                class="flex gap-2"
                            >
                                <Check
                                    class="mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0">{{
                                    citedFact(id, fit.facts)
                                }}</span>
                            </li>
                        </ul>
                    </li>
                </ul>
            </div>

            <div v-if="lists.missing.length > 0" data-test="missing">
                <h4 class="mb-2 font-medium">{{ t('jobs.fit.missing') }}</h4>
                <ul class="space-y-3">
                    <li
                        v-for="(item, position) in lists.missing"
                        :key="position"
                        class="border-l-2 pl-3"
                    >
                        <p class="flex flex-wrap items-center gap-2">
                            {{ item.text }}
                            <Badge
                                v-if="item.importance === 'preferred'"
                                variant="secondary"
                                >{{ t('jobs.fit.preferred') }}</Badge
                            >
                        </p>
                        <p class="text-muted-foreground">
                            {{
                                t('jobs.fit.in_advert', {
                                    quote: item.quote ?? '',
                                })
                            }}
                        </p>
                    </li>
                </ul>
            </div>

            <div v-if="lists.confirm.length > 0" data-test="confirm">
                <h4 class="mb-2 font-medium">{{ t('jobs.fit.confirm') }}</h4>
                <ul class="space-y-3">
                    <li
                        v-for="(item, position) in lists.confirm"
                        :key="position"
                        class="border-l-2 pl-3"
                    >
                        <p>{{ item.text }}</p>
                        <p v-if="item.quote" class="text-muted-foreground">
                            {{ t('jobs.fit.in_advert', { quote: item.quote }) }}
                        </p>
                    </li>
                </ul>
            </div>

            <details>
                <summary class="cursor-pointer text-muted-foreground">
                    {{ t('jobs.fit.how') }}
                </summary>
                <p class="mt-2">{{ t('jobs.fit.how_text') }}</p>
            </details>
        </div>
        <p
            v-else-if="!working && !stopped"
            class="text-sm text-muted-foreground"
        >
            {{ t('jobs.fit.none') }}
        </p>
    </section>
</template>
