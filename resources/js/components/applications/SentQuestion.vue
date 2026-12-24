<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import type { sentVia } from '@/lib/applications';
import { today } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { status } from '@/routes/applications';

const props = defineProps<{
    applicationId: number;
    /** The last change this page knows about. */
    seen: number | null;
    via: (typeof sentVia)[number];
}>();

/** A no lasts until the person comes back from the form again. */
const asking = ref(true);
const form = useForm({ state: '' });

useEventListener(document, 'visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        asking.value = true;
    }
});
// Two windows side by side are both visible all the time.
useEventListener(window, 'focus', () => (asking.value = true));

function sent(): void {
    form.transform(() => ({
        state: 'sent',
        seen: props.seen,
        day: today(),
        sent_via: props.via,
    })).post(status(props.applicationId).url, { preserveScroll: 'errors' });
}
</script>

<template>
    <!-- Always in sight, because the person comes back to where they were. -->
    <section
        class="rounded-xl border bg-background p-4 text-sm"
        :class="{ 'sticky top-2 z-10 shadow-md': asking }"
        aria-labelledby="kit-sent"
        data-test="sent-question"
    >
        <div v-if="asking" class="space-y-3">
            <h3 id="kit-sent" class="text-base font-medium">
                {{ t('kit.sent_question') }}
            </h3>
            <div class="flex flex-wrap gap-2">
                <Button
                    :disabled="form.processing"
                    data-test="sent-yes"
                    @click="sent"
                    >{{ t('kit.sent_yes') }}</Button
                >
                <Button
                    variant="outline"
                    :disabled="form.processing"
                    data-test="sent-no"
                    @click="asking = false"
                    >{{ t('kit.sent_no') }}</Button
                >
            </div>
            <InputError
                v-if="form.errors.state"
                role="alert"
                :message="form.errors.state"
            />
        </div>
        <p v-else id="kit-sent" role="status">{{ t('kit.not_sent') }}</p>
    </section>
</template>
