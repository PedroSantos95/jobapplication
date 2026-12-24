<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleCheck } from '@lucide/vue';
import { nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { Approval } from '@/lib/applications';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { approve, reopen } from '@/routes/applications';
import { index as tasks } from '@/routes/helper-tasks';

const props = defineProps<{
    applicationId: number;
    /** The one on the screen. */
    version: number;
    approval: Approval | null;
    /** Whether the AI is writing another version. */
    working: boolean;
    /** The one the person is going through. */
    batch?: number;
}>();

const processing = ref(false);
const status = ref<HTMLElement>();

const options = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
    // The button that was used is gone.
    onSuccess: () => void nextTick(() => status.value?.focus()),
};
</script>

<template>
    <section
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="approval"
        data-test="approval"
    >
        <h3 id="approval" class="mb-2 text-base font-medium">
            {{ t('applications.approval') }}
        </h3>
        <div ref="status" tabindex="-1" class="mb-4 space-y-1 outline-none">
            <template v-if="approval">
                <p class="flex items-start gap-2 font-medium">
                    <CircleCheck
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    {{
                        t('applications.approved_by', {
                            version: approval.version,
                            name: approval.approved_by,
                            time: formatMoment(approval.approved_at),
                        })
                    }}
                </p>
                <p class="text-muted-foreground">
                    {{ t('applications.approved_help') }}
                </p>
            </template>
            <template v-else-if="working">
                <p>{{ t('applications.refused.being_written') }}</p>
                <Link :href="tasks()" class="underline underline-offset-4">{{
                    t('applications.open_tasks')
                }}</Link>
            </template>
            <p v-else>{{ t('applications.approve_help') }}</p>
        </div>
        <Button
            v-if="approval"
            variant="outline"
            :disabled="processing"
            @click="
                router.delete(
                    reopen(props.applicationId, { query: { batch } }).url,
                    options,
                )
            "
            >{{ t('applications.reopen') }}</Button
        >
        <Button
            v-else-if="!working"
            :disabled="processing"
            data-test="approve"
            @click="
                router.post(
                    approve(props.applicationId).url,
                    { version, batch },
                    options,
                )
            "
            >{{ t('applications.approve', { version }) }}</Button
        >
    </section>
</template>
