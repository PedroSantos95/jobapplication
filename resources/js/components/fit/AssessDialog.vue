<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Gauge } from '@lucide/vue';
import { ref, watch } from 'vue';
import AiSelect from '@/components/AiSelect.vue';
import ReadinessAlerts from '@/components/applications/ReadinessAlerts.vue';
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
import type { AiChoice, AiName } from '@/lib/ai';
import { canAsk } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { fit } from '@/routes/jobs';

const props = defineProps<{
    jobs: number[];
    readiness: Readiness;
    ai: AiChoice;
}>();
const emit = defineEmits<{ asked: [] }>();

const open = defineModel<boolean>('open', { required: true });
const processing = ref(false);
const chosenAi = ref<AiName>(props.ai.default);

watch(open, (now) => {
    if (now) {
        chosenAi.value = props.ai.default;
    }
});

function submit(): void {
    router.post(
        fit().url,
        { jobs: props.jobs, ai: chosenAi.value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (processing.value = true),
            onSuccess: () => emit('asked'),
            onFinish: () => {
                processing.value = false;
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('jobs.fit.assess') }}</DialogTitle>
                <DialogDescription>{{
                    t('jobs.fit.dialog_description')
                }}</DialogDescription>
            </DialogHeader>

            <p v-if="jobs.length > 1" class="text-sm">
                {{ t('jobs.fit.dialog_selected', { count: jobs.length }) }}
            </p>
            <ReadinessAlerts :readiness="readiness" />
            <AiSelect
                v-if="canAsk(readiness)"
                id="fit-ai"
                v-model="chosenAi"
                :ai="ai"
            />

            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    v-if="canAsk(readiness)"
                    :disabled="processing"
                    data-test="assess"
                    @click="submit"
                >
                    <Gauge />
                    {{ t('jobs.fit.assess') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
