<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { days as saveDays } from '@/routes/reminders';

const props = defineProps<{ days: number }>();

const open = ref(false);
const form = useForm<{ days: number | string }>({ days: props.days });

watch(open, () => {
    form.clearErrors();
    form.days = props.days;
});

function submit(): void {
    form.patch(saveDays().url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm" data-test="change-days">{{
                t('follow_ups.change_days')
            }}</Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('follow_ups.change_days') }}</DialogTitle>
                <DialogDescription>{{
                    t('follow_ups.days_description')
                }}</DialogDescription>
            </DialogHeader>
            <form
                id="follow-up-days-form"
                class="grid gap-2"
                @submit.prevent="submit"
            >
                <Label for="follow-up-days">{{
                    t('follow_ups.field.days')
                }}</Label>
                <Input
                    id="follow-up-days"
                    v-model="form.days"
                    type="number"
                    inputmode="numeric"
                    min="1"
                    max="29"
                    required
                    :aria-invalid="Boolean(form.errors.days)"
                    aria-describedby="follow-up-days-error"
                />
                <InputError
                    id="follow-up-days-error"
                    role="alert"
                    :message="form.errors.days"
                />
            </form>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    type="submit"
                    form="follow-up-days-form"
                    :disabled="form.processing"
                    >{{ t('common.save') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
