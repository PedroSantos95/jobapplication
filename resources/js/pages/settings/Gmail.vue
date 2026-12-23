<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CircleCheck } from '@lucide/vue';
import { ref } from 'vue';
import ConnectGmail from '@/components/gmail/ConnectGmail.vue';
import Heading from '@/components/Heading.vue';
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
import type { GmailStatus } from '@/lib/gmail';
import { t } from '@/lib/i18n';
import { destroy, show } from '@/routes/gmail';
import { index as settings } from '@/routes/settings';

defineProps<{
    status: GmailStatus;
    connected_at: string | null;
    daily_limit: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('gmail.title'), href: show() },
        ],
    },
});

const confirming = ref(false);
const processing = ref(false);

function disconnect(): void {
    router.delete(destroy().url, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => {
            processing.value = false;
            confirming.value = false;
        },
    });
}
</script>

<template>
    <Head :title="t('gmail.title')" />

    <div class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('gmail.title')"
            :description="t('gmail.description')"
        />

        <section class="space-y-4 rounded-xl border p-4">
            <ConnectGmail v-if="status !== 'ready'" :status="status" />
            <div v-else class="space-y-3 text-sm" data-test="connected">
                <p class="flex items-start gap-2 font-medium">
                    <CircleCheck
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    {{
                        t('gmail.connected_since', {
                            time: formatMoment(connected_at ?? ''),
                        })
                    }}
                </p>
                <p>{{ t('gmail.permission') }}</p>
                <Button variant="outline" @click="confirming = true">{{
                    t('gmail.disconnect')
                }}</Button>
            </div>
            <p
                v-if="status !== 'unavailable'"
                class="text-sm text-muted-foreground"
            >
                {{ t('gmail.limit_help', { limit: daily_limit }) }}
            </p>
        </section>
    </div>

    <Dialog v-model:open="confirming">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('gmail.disconnect_title') }}</DialogTitle>
                <DialogDescription>{{
                    t('gmail.disconnect_description')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="processing"
                    data-test="disconnect"
                    @click="disconnect"
                    >{{ t('gmail.disconnect') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
