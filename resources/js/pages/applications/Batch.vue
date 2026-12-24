<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { CircleAlert, ListChecks, RotateCcw, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import TaskAiChange from '@/components/TaskAiChange.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { stoppedReason } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { countStates, countsText, heldBy, isGoing } from '@/lib/batches';
import type { BatchItem, BatchState } from '@/lib/batches';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { index, show as showApplication } from '@/routes/applications';
import { ai, cancel, retry, review } from '@/routes/batches';
import { show as showJob } from '@/routes/jobs';

const props = defineProps<{
    batch: { id: number; created_at: string };
    items: BatchItem[];
    helper: Readiness['helper'];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.applications'), href: index() },
            { title: t('batches.title'), href: '#' },
        ],
    },
});

const variants: Record<BatchState, BadgeVariants['variant']> = {
    to_review: 'default',
    writing: 'secondary',
    waiting: 'outline',
    stopped: 'destructive',
    approved: 'secondary',
    discarded: 'outline',
    cancelled: 'outline',
    left_out: 'outline',
};

const counts = computed(() => countStates(props.items));
const held = computed(() => heldBy(props.items));
const going = computed(() => isGoing(counts.value));
/** Everything was seen once, so the review starts over with what is left. */
const onlyLater = computed(() =>
    props.items.every((item) => item.state !== 'to_review' || item.later),
);

const processing = ref(false);

function send(url: string): void {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}

const poll = usePoll(4000, {}, { autoStart: false });
watch(going, (now) => (now ? poll.start() : poll.stop()), { immediate: true });

/** Where the title leads. One left out leads to what it already had. */
function link(item: BatchItem): string | null {
    if (item.application_id !== null) {
        return showApplication(
            item.application_id,
            item.state === 'to_review'
                ? { query: { batch: props.batch.id } }
                : undefined,
        ).url;
    }

    return item.job_posting_id === null
        ? null
        : showJob(item.job_posting_id).url;
}
</script>

<template>
    <Head :title="t('batches.title')" />

    <div class="w-full max-w-3xl px-4 py-6 wrap-anywhere">
        <Heading
            :title="t('batches.title')"
            :description="
                t('batches.created_at', {
                    time: formatMoment(batch.created_at),
                })
            "
        />

        <p
            class="mb-4 flex items-center gap-2 text-sm"
            aria-live="polite"
            data-test="progress"
        >
            <Spinner v-if="counts.writing" />
            {{ countsText(counts) }}
        </p>

        <Alert
            v-if="held.length > 0 || (going && helper !== 'ready')"
            class="mb-4"
            data-test="held"
        >
            <CircleAlert />
            <AlertDescription class="text-foreground">
                <p v-if="helper !== 'ready'">
                    {{ t('applications.helper_away') }}
                </p>
                <div v-for="task in held" :key="task.id">
                    <TaskAiChange
                        :task="task"
                        :url="ai(batch.id).url"
                        :label="t('batches.use_other_ai')"
                    />
                </div>
            </AlertDescription>
        </Alert>

        <div class="mb-6 flex flex-wrap gap-2">
            <Button
                v-if="counts.to_review"
                :disabled="processing"
                data-test="review"
                @click="send(review(batch.id).url)"
            >
                <ListChecks />
                {{
                    onlyLater
                        ? t('batches.review_later', {
                              count: counts.to_review,
                          })
                        : t('batches.review', { count: counts.to_review })
                }}
            </Button>
            <Button
                v-if="counts.waiting"
                variant="outline"
                :disabled="processing"
                data-test="cancel-waiting"
                @click="send(cancel(batch.id).url)"
            >
                <X />
                {{ t('batches.cancel', { count: counts.waiting }) }}
            </Button>
        </div>

        <p v-if="going" class="mb-4 text-sm text-muted-foreground">
            {{ t('batches.may_close') }}
        </p>

        <ul class="divide-y rounded-xl border">
            <li
                v-for="item in items"
                :key="item.id"
                class="p-4"
                data-test="batch-item"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        v-if="link(item)"
                        :href="link(item) ?? ''"
                        class="font-medium underline-offset-4 hover:underline"
                        >{{ item.job_title }}</Link
                    >
                    <span v-else class="font-medium">{{ item.job_title }}</span>
                    <Badge :variant="variants[item.state]">{{
                        t(`batches.state.${item.state}`)
                    }}</Badge>
                    <Badge
                        v-if="item.later && item.state === 'to_review'"
                        variant="outline"
                        >{{ t('batches.later_badge') }}</Badge
                    >
                </div>
                <p class="text-sm">{{ item.job_company }}</p>
                <p
                    v-if="item.left_out"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{ t(`batches.left_out.${item.left_out}`) }}
                </p>
                <div
                    v-if="item.state === 'stopped' && item.task"
                    class="mt-1 text-sm"
                >
                    <p>{{ stoppedReason(item.task) }}</p>
                    <TaskAiChange :task="item.task" />
                </div>
                <Button
                    v-if="
                        item.state === 'stopped' || item.state === 'cancelled'
                    "
                    variant="outline"
                    size="sm"
                    class="mt-2"
                    :disabled="processing"
                    :aria-label="
                        t('batches.retry_label', { title: item.job_title })
                    "
                    data-test="retry"
                    @click="send(retry({ batch: batch.id, item: item.id }).url)"
                >
                    <RotateCcw />
                    {{ t('batches.retry') }}
                </Button>
            </li>
        </ul>
    </div>
</template>
