<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowLeftRight } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { aiLabel } from '@/lib/ai';
import type { AiName, TaskAi } from '@/lib/ai';
import { t } from '@/lib/i18n';
import { ai } from '@/routes/helper-tasks';

/** Says when a task waits for its AI, and offers the other one. */
const props = defineProps<{ task: TaskAi & { id: string } }>();

const processing = ref(false);

function change(to: AiName): void {
    router.post(
        ai(props.task.id).url,
        { ai: to },
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <p v-if="task.waits_for_ai && task.ai_provider" data-test="waits-for-ai">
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
    </Button>
</template>
