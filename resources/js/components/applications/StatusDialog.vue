<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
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
import { dayLabel, sentVia } from '@/lib/applications';
import type {
    ApplicationEvent,
    ApplicationHistory,
    ApplicationSummary,
} from '@/lib/applications';
import { dayOf, formatDay, toDateTimeInput, today } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { correct, status } from '@/routes/applications';

const props = defineProps<{
    application: ApplicationSummary;
    /** To correct this event, instead of recording what came next. */
    correcting?: {
        event: ApplicationEvent;
        options: NonNullable<ApplicationHistory['correction']>;
    };
}>();

const open = defineModel<boolean>('open', { required: true });

/** The button that opened this is gone, so the page says where the focus goes. */
const emit = defineEmits<{ openerGone: [] }>();
let opener: Element | null = null;

function returnFocus(event: Event): void {
    if (opener && !opener.isConnected) {
        event.preventDefault();
        emit('openerGone');
    }
}

/** The choice for a change that never happened. */
const undo = 'undo';

const form = useForm({
    state: '',
    day: '',
    sent_via: '',
    interview_at: '',
    note: '',
});

const options = computed(() => {
    const { correcting, application } = props;

    return [
        ...(correcting?.options.states ?? application.next_states).map(
            (value) => ({
                value: value as string,
                label: t(`applications.state.${value}`),
            }),
        ),
        ...(correcting
            ? [
                  {
                      value: undo,
                      label: t('applications.status.never_happened', {
                          state: t(
                              `applications.state.${correcting.options.back_to}`,
                          ),
                      }),
                  },
              ]
            : []),
    ];
});

const viaOptions = sentVia.map((value) => ({
    value,
    label: t(`applications.sent_via.${value}`),
}));

const needsApproval = computed(
    () =>
        !props.correcting &&
        ['draft', 'in_review'].includes(props.application.state),
);

watch(
    open,
    (now) => {
        if (!now) {
            return;
        }

        opener = document.activeElement;
        const event = props.correcting?.event;
        form.clearErrors();
        form.state =
            event?.to_state ??
            (options.value.length === 1 ? options.value[0].value : '');
        form.day = event ? dayOf(event.occurred_at) : today();
        form.sent_via = event?.sent_via ?? '';
        form.interview_at = event?.interview_at
            ? toDateTimeInput(event.interview_at)
            : '';
        form.note = event?.note ?? '';
    },
    { immediate: true },
);

function submit(): void {
    const { application, correcting } = props;

    form.transform((data) => ({
        ...data,
        state: data.state === undo ? null : data.state,
        seen: application.last_change,
    })).post((correcting ? correct : status)(application.id).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent @close-auto-focus="returnFocus">
            <DialogHeader>
                <DialogTitle>{{
                    correcting
                        ? t('applications.status.correct')
                        : t('applications.status.change')
                }}</DialogTitle>
                <DialogDescription class="wrap-anywhere">
                    <template v-if="correcting">{{
                        t('applications.status.correct_description', {
                            state: t(
                                `applications.state.${correcting.event.to_state}`,
                            ),
                            day: formatDay(dayOf(correcting.event.occurred_at)),
                        })
                    }}</template>
                    <template v-else>
                        {{ application.job_title }},
                        {{ application.job_company }}.
                        {{
                            t('applications.status.current', {
                                state: t(
                                    `applications.state.${application.state}`,
                                ),
                            })
                        }}
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form
                id="application-status"
                class="space-y-4"
                @submit.prevent="submit"
            >
                <p v-if="needsApproval" class="text-sm">
                    {{ t('applications.status.approve_first') }}
                </p>

                <div class="grid gap-2">
                    <Label for="status-state">{{
                        t('applications.status.field.state')
                    }}</Label>
                    <OptionSelect
                        id="status-state"
                        v-model="form.state"
                        :options="options"
                        :placeholder="t('applications.status.choose')"
                        :aria-invalid="Boolean(form.errors.state)"
                        aria-describedby="status-state-error"
                    />
                    <InputError
                        id="status-state-error"
                        role="alert"
                        :message="form.errors.state"
                    />
                </div>

                <div v-if="form.state !== undo" class="grid gap-2">
                    <Label for="status-day">{{ dayLabel(form.state) }}</Label>
                    <Input
                        id="status-day"
                        v-model="form.day"
                        type="date"
                        required
                        :max="today()"
                        :aria-invalid="Boolean(form.errors.day)"
                        aria-describedby="status-day-error"
                    />
                    <InputError
                        id="status-day-error"
                        role="alert"
                        :message="form.errors.day"
                    />
                </div>

                <div v-if="form.state === 'sent'" class="grid gap-2">
                    <Label for="status-via">{{
                        t('applications.status.field.sent_via')
                    }}</Label>
                    <OptionSelect
                        id="status-via"
                        v-model="form.sent_via"
                        :options="viaOptions"
                        :placeholder="t('applications.status.choose')"
                        :aria-invalid="Boolean(form.errors.sent_via)"
                        aria-describedby="status-via-error"
                    />
                    <InputError
                        id="status-via-error"
                        role="alert"
                        :message="form.errors.sent_via"
                    />
                </div>

                <div v-if="form.state === 'interview'" class="grid gap-2">
                    <Label for="status-interview">{{
                        t('applications.status.field.interview_at')
                    }}</Label>
                    <Input
                        id="status-interview"
                        v-model="form.interview_at"
                        type="datetime-local"
                        :aria-invalid="Boolean(form.errors.interview_at)"
                        aria-describedby="status-interview-error"
                    />
                    <InputError
                        id="status-interview-error"
                        role="alert"
                        :message="form.errors.interview_at"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="status-note">{{
                        t('applications.status.field.note_optional')
                    }}</Label>
                    <Textarea
                        id="status-note"
                        v-model="form.note"
                        rows="3"
                        maxlength="2000"
                        :aria-invalid="Boolean(form.errors.note)"
                        aria-describedby="status-note-error"
                    />
                    <InputError
                        id="status-note-error"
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
                    form="application-status"
                    :disabled="form.processing || form.state === ''"
                    >{{ t('common.save') }}</Button
                >
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>
</template>
