<script setup lang="ts">
import { Head, router, usePoll } from '@inertiajs/vue3';
import { ListTodo, RotateCcw, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    cancel,
    retry,
} from '@/actions/App/Http/Controllers/HelperTaskController';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import TaskAiChange from '@/components/TaskAiChange.vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatMoment } from '@/lib/dates';
import { isActive, taskAi, taskError, taskName } from '@/lib/helperTasks';
import type { HelperTask, HelperTaskState } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { index } from '@/routes/helper-tasks';
import { index as settings } from '@/routes/settings';

const props = defineProps<{ tasks: HelperTask[] }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('helper_tasks.title'), href: index() },
        ],
    },
});

const variants: Record<HelperTaskState, BadgeVariants['variant']> = {
    queued: 'outline',
    running: 'secondary',
    waiting_for_user: 'default',
    succeeded: 'secondary',
    failed: 'destructive',
    cancelled: 'outline',
};

const processing = ref(false);
const repeating = ref<HelperTask | null>(null);

const poll = usePoll(5000, { only: ['tasks'] }, { autoStart: false });
const changing = computed(() => props.tasks.some(isActive));

watch(changing, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});

function details(task: HelperTask): string {
    return [
        taskAi(task),
        t('helper_tasks.created_at', { time: formatMoment(task.created_at) }),
        task.finished_at &&
            t('helper_tasks.finished_at', {
                time: formatMoment(task.finished_at),
            }),
        task.attempts > 1 &&
            t('helper_tasks.attempts', {
                attempt: task.attempts,
                max: task.max_attempts,
            }),
    ]
        .filter(Boolean)
        .join(' · ');
}

function send(url: string, data: { confirmed?: boolean } = {}): void {
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => {
            processing.value = false;
            repeating.value = null;
        },
    });
}

function askOrRetry(task: HelperTask): void {
    if (task.may_have_submitted) {
        repeating.value = task;

        return;
    }

    send(retry(task.id).url);
}
</script>

<template>
    <Head :title="t('helper_tasks.title')" />

    <EmptyPage
        v-if="tasks.length === 0"
        :title="t('helper_tasks.title')"
        :description="t('helper_tasks.description')"
        :empty-title="t('helper_tasks.empty_title')"
        :empty-description="t('helper_tasks.empty_description')"
        :icon="ListTodo"
    />

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('helper_tasks.title')"
            :description="t('helper_tasks.description')"
        />

        <ul class="divide-y rounded-xl border">
            <li
                v-for="task in tasks"
                :key="task.id"
                class="p-4 wrap-anywhere"
                data-test="helper-task"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <p class="font-medium">{{ taskName(task.type) }}</p>
                    <Badge :variant="variants[task.state]">{{
                        t(`helper_tasks.state.${task.state}`)
                    }}</Badge>
                </div>
                <p v-if="task.error_code" class="mt-1 text-sm">
                    {{ taskError(task.error_code, task.ai_provider) }}
                </p>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ details(task) }}
                </p>
                <div class="text-sm">
                    <TaskAiChange :task="task" />
                </div>
                <div
                    v-if="task.can_retry || task.can_cancel"
                    class="mt-3 flex flex-wrap gap-2"
                >
                    <Button
                        v-if="task.can_retry"
                        variant="outline"
                        size="sm"
                        :disabled="processing"
                        @click="askOrRetry(task)"
                    >
                        <RotateCcw />
                        {{ t('helper_tasks.retry') }}
                    </Button>
                    <Button
                        v-if="task.can_cancel"
                        variant="ghost"
                        size="sm"
                        :disabled="processing"
                        @click="send(cancel(task.id).url)"
                    >
                        <X />
                        {{ t('helper_tasks.cancel') }}
                    </Button>
                </div>
            </li>
        </ul>
    </div>

    <Dialog
        :open="repeating !== null"
        @update:open="(open) => !open && (repeating = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('helper_tasks.repeat_title') }}</DialogTitle>
                <DialogDescription>{{
                    t('helper_tasks.repeat_description')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    :disabled="processing"
                    @click="
                        repeating &&
                        send(retry(repeating.id).url, { confirmed: true })
                    "
                    >{{ t('helper_tasks.repeat_confirm') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
