<script setup lang="ts">
import { router, usePoll } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    runItJobs,
    updateItJobs,
} from '@/actions/App/Http/Controllers/Admin/SettingsController';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { feedResult, lastChangeText } from '@/lib/admin';
import type { JobFeed } from '@/lib/admin';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';

const props = defineProps<{ feed: JobFeed }>();

const processing = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};

const waiting = computed(() => props.feed.running || props.feed.due);
const poll = usePoll(4000, { only: ['itJobs'] }, { autoStart: false });
watch(waiting, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});

const rows = computed(() => {
    const { feed } = props;
    const { counts } = feed;

    return [
        { label: t('admin.feed.open_jobs'), value: String(feed.open_jobs) },
        feed.finished_at && {
            label: t('admin.feed.last_run'),
            value: formatMoment(feed.finished_at),
        },
        feed.finished_at && {
            label: t('admin.feed.result'),
            value: t(`admin.feed.result.${feedResult(feed)}`),
        },
        feed.finished_at &&
            counts && {
                label: t('admin.feed.counts'),
                value: [
                    t('admin.feed.created', { count: counts.created }),
                    t('admin.feed.updated', { count: counts.updated }),
                    t('admin.feed.closed', { count: counts.closed }),
                    counts.skipped > 0 &&
                        t('admin.feed.skipped', { count: counts.skipped }),
                ]
                    .filter(Boolean)
                    .join(' · '),
            },
        feed.enabled &&
            feed.configured &&
            !waiting.value &&
            feed.next_run_at && {
                label: t('admin.feed.next_run'),
                value: formatMoment(feed.next_run_at),
            },
    ].filter((row) => !!row);
});
</script>

<template>
    <section class="space-y-3 rounded-xl border p-4" data-test="itjobs">
        <div class="flex items-center justify-between gap-4">
            <Label for="itjobs" class="text-base">{{
                t('admin.itjobs')
            }}</Label>
            <Switch
                id="itjobs"
                :model-value="feed.enabled"
                :disabled="processing || (!feed.enabled && !feed.configured)"
                aria-describedby="itjobs-description"
                @update:model-value="
                    router.put(updateItJobs().url, { enabled: $event }, options)
                "
            />
        </div>
        <div
            id="itjobs-description"
            class="space-y-2 text-sm text-muted-foreground"
        >
            <p>{{ t('admin.itjobs_description') }}</p>
            <p v-if="!feed.configured" class="text-destructive">
                {{ t('admin.itjobs_no_key') }}
            </p>
        </div>

        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div v-for="row in rows" :key="row.label">
                <dt class="text-xs text-muted-foreground">{{ row.label }}</dt>
                <dd>{{ row.value }}</dd>
            </div>
        </dl>
        <p
            v-if="feed.finished_at && feed.problem"
            class="text-sm text-destructive"
            data-test="itjobs-problem"
        >
            {{ t(`admin.feed.problem.${feed.problem}`) }}
        </p>

        <div
            v-if="feed.enabled && feed.configured"
            class="flex flex-wrap items-center gap-3"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="processing || waiting"
                @click="router.post(runItJobs().url, {}, options)"
            >
                <Spinner v-if="waiting" />
                <RefreshCw v-else />
                {{ t('admin.feed.run') }}
            </Button>
            <p
                v-if="waiting"
                class="text-sm text-muted-foreground"
                role="status"
            >
                {{
                    feed.running ? t('admin.feed.running') : t('admin.feed.due')
                }}
            </p>
        </div>

        <p class="text-sm wrap-anywhere text-muted-foreground">
            {{ lastChangeText(feed.last_change) }}
        </p>
    </section>
</template>
