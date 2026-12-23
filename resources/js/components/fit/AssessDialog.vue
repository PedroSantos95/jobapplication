<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Gauge } from '@lucide/vue';
import { ref } from 'vue';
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
import { canAsk } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { fit } from '@/routes/jobs';

const props = defineProps<{ jobs: number[]; readiness: Readiness }>();
const emit = defineEmits<{ asked: [] }>();

const open = defineModel<boolean>('open', { required: true });
const processing = ref(false);

function submit(): void {
    router.post(
        fit().url,
        { jobs: props.jobs },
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
