<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CircleAlert, ExternalLink } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { t } from '@/lib/i18n';
import { formOutcome } from '@/routes/applications';

const props = defineProps<{ applicationId: number; jobUrl: string | null }>();

const asking = ref(false);
const form = useForm({ sent: true, state: '' });

function answer(sent: boolean): void {
    form.transform(() => ({ sent })).post(
        formOutcome(props.applicationId).url,
        {
            preserveScroll: true,
            onFinish: () => (asking.value = false),
        },
    );
}
</script>

<template>
    <Alert class="mb-6" data-test="unknown">
        <CircleAlert />
        <AlertTitle class="line-clamp-none">{{
            t('applications.unknown_title')
        }}</AlertTitle>
        <AlertDescription class="text-foreground">
            <p>{{ t('applications.unknown_description') }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <Button v-if="jobUrl" variant="outline" size="sm" as-child>
                    <a :href="jobUrl" target="_blank" rel="noopener noreferrer">
                        <ExternalLink />
                        {{ t('applications.unknown_open') }}
                    </a>
                </Button>
                <Button
                    size="sm"
                    :disabled="form.processing"
                    @click="answer(true)"
                    >{{ t('applications.unknown_sent') }}</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="form.processing"
                    @click="asking = true"
                    >{{ t('applications.unknown_not_sent') }}</Button
                >
            </div>
            <InputError :message="form.errors.state" />
        </AlertDescription>
    </Alert>

    <Dialog v-model:open="asking">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('applications.unknown_confirm_title')
                }}</DialogTitle>
                <DialogDescription>{{
                    t('applications.unknown_confirm')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button :disabled="form.processing" @click="answer(false)">{{
                    t('applications.unknown_not_sent')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
