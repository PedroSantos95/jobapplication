<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowLeftRight, Play } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { aiLabel, aiWords } from '@/lib/ai';
import type { AiName, TaskAi } from '@/lib/ai';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { ai } from '@/routes/helper-tasks';
import { resume } from '@/routes/helpers/ai';

/** Says when a task waits for its AI, and offers the other one. */
const props = defineProps<{
    task: TaskAi & { id: string };
    /** Where the change goes, when it is not only for this task. */
    url?: string;
    /** Says what the change is for. */
    label?: string;
}>();

const processing = ref(false);

function change(to: AiName): void {
    send(props.url ?? ai(props.task.id).url, to);
}

function send(url: string, name: AiName): void {
    router.post(
        url,
        { ai: name },
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <template v-if="task.resumes_at && task.ai_provider">
        <p data-test="limit">
            {{
                t(task.resume_is_guess ? 'ai.limit_guess' : 'ai.limit_until', {
                    ...aiWords(task.ai_provider),
                    time: formatMoment(task.resumes_at),
                })
            }}
        </p>
        <Button
            variant="outline"
            size="sm"
            class="mt-2 mr-2"
            :disabled="processing"
            data-test="resume-ai"
            @click="send(resume().url, task.ai_provider)"
        >
            <Play />
            {{ t('ai.resume') }}
        </Button>
    </template>
    <p
        v-else-if="task.waits_for_ai && task.ai_provider"
        data-test="waits-for-ai"
    >
        {{ t('ai.waiting', { ai: aiLabel(task.ai_provider) }) }}
    </p>
    <Button
        v-if="task.other_ai"
        variant="outline"
        size="sm"
        class="mt-2"
        :disabled="processing"
        data-test="use-other-ai"
        @click="change(task.other_ai)"
    >
        <ArrowLeftRight />
        {{ t('ai.use_other', { ai: aiLabel(task.other_ai) }) }}
        <span v-if="label" class="sr-only">{{ label }}</span>
    </Button>
</template>
