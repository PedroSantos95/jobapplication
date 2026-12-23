<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { updateLinkedIn } from '@/actions/App/Http/Controllers/Admin/SettingsController';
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
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { edit } from '@/routes/admin/settings';
import { index as settings } from '@/routes/settings';

const props = defineProps<{
    linkedIn: {
        enabled: boolean;
        last_change: { enabled: boolean; by: string | null; at: string } | null;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('admin.title'), href: edit() },
        ],
    },
});

const processing = ref(false);
const confirming = ref(false);

const lastChange = computed(() => {
    const change = props.linkedIn.last_change;

    return change === null
        ? t('admin.never_changed')
        : t(change.enabled ? 'admin.last_on' : 'admin.last_off', {
              name: change.by ?? t('admin.deleted_account'),
              time: formatMoment(change.at),
          });
});

function save(enabled: boolean): void {
    router.put(
        updateLinkedIn().url,
        { enabled },
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => {
                processing.value = false;
                confirming.value = false;
            },
        },
    );
}

/** The switch only moves once the server has answered. */
function change(enabled: boolean): void {
    if (enabled) {
        confirming.value = true;
    } else {
        save(false);
    }
}
</script>

<template>
    <Head :title="t('admin.settings_title')" />

    <div class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('admin.settings_title')"
            :description="t('admin.settings_description')"
        />

        <section class="space-y-3 rounded-xl border p-4">
            <div class="flex items-center justify-between gap-4">
                <Label for="linkedin" class="text-base">{{
                    t('admin.linkedin')
                }}</Label>
                <Switch
                    id="linkedin"
                    :model-value="linkedIn.enabled"
                    :disabled="processing"
                    aria-describedby="linkedin-description"
                    @update:model-value="change"
                />
            </div>
            <div
                id="linkedin-description"
                class="space-y-2 text-sm text-muted-foreground"
            >
                <p>{{ t('admin.linkedin_description') }}</p>
                <p>{{ t('admin.linkedin_risk') }}</p>
            </div>
            <p
                class="text-sm wrap-anywhere text-muted-foreground"
                data-test="last-change"
            >
                {{ lastChange }}
            </p>
        </section>
    </div>

    <Dialog v-model:open="confirming">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('admin.linkedin_confirm') }}</DialogTitle>
                <DialogDescription>{{
                    t('admin.linkedin_risk')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button :disabled="processing" @click="save(true)">{{
                    t('admin.turn_on')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
