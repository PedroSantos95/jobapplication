<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { addDays, today } from '@/lib/dates';
import { automaticData, isAutomatic } from '@/lib/followUps';
import type { FollowUp } from '@/lib/followUps';
import { t } from '@/lib/i18n';
import { automatic, store, update } from '@/routes/reminders';

const props = defineProps<{
    /** For a new reminder. */
    applicationId?: number;
    /** To postpone this one instead. */
    postponing?: FollowUp;
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ saved: [] }>();
const form = useForm({ day: '', note: '' });
let saved = false;

watch(open, (now) => {
    if (now) {
        saved = false;
        form.clearErrors();
        form.day = addDays(today(), 7);
        form.note = '';
    }
});

function submit(): void {
    const item = props.postponing;
    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            saved = true;
            open.value = false;
        },
    };

    if (item === undefined) {
        form.transform((data) => data).post(
            store(props.applicationId ?? 0).url,
            options,
        );

        return;
    }

    form.transform(({ day }) => ({
        day,
        choice: 'postponed',
        ...automaticData(item),
    }));

    if (isAutomatic(item)) {
        form.post(automatic(item.application.id).url, options);
    } else {
        form.patch(update(item.reminder_id ?? 0).url, options);
    }
}

/** The button that opened this may be gone with its reminder. */
function returnFocus(event: Event): void {
    if (saved) {
        event.preventDefault();
        emit('saved');
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent @close-auto-focus="returnFocus">
            <DialogHeader>
                <DialogTitle>{{
                    postponing ? t('follow_ups.postpone') : t('follow_ups.add')
                }}</DialogTitle>
                <DialogDescription>{{
                    postponing
                        ? t('follow_ups.postpone_description')
                        : t('follow_ups.add_description')
                }}</DialogDescription>
            </DialogHeader>

            <form id="reminder" class="space-y-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="reminder-day">{{
                        t('follow_ups.field.day')
                    }}</Label>
                    <Input
                        id="reminder-day"
                        v-model="form.day"
                        type="date"
                        required
                        :min="postponing ? addDays(today(), 1) : today()"
                        :aria-invalid="Boolean(form.errors.day)"
                        aria-describedby="reminder-day-error"
                    />
                    <InputError
                        id="reminder-day-error"
                        role="alert"
                        :message="form.errors.day"
                    />
                </div>
                <div v-if="!postponing" class="grid gap-2">
                    <Label for="reminder-note">{{
                        t('follow_ups.field.note')
                    }}</Label>
                    <Textarea
                        id="reminder-note"
                        v-model="form.note"
                        rows="3"
                        maxlength="500"
                        required
                        :aria-invalid="Boolean(form.errors.note)"
                        aria-describedby="reminder-note-error"
                    />
                    <InputError
                        id="reminder-note-error"
                        role="alert"
                        :message="form.errors.note"
                    />
                </div>
            </form>

            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    type="submit"
                    form="reminder"
                    :disabled="form.processing"
                    >{{
                        postponing ? t('follow_ups.postpone') : t('common.save')
                    }}</Button
                >
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>
</template>
