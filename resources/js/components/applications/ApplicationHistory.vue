<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import StatusDialog from '@/components/applications/StatusDialog.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type {
    ApplicationEvent,
    ApplicationHistory,
    ApplicationSummary,
} from '@/lib/applications';
import { dayOf, formatDay, formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { note } from '@/routes/applications';

const props = defineProps<{
    application: ApplicationSummary;
    history: ApplicationHistory;
}>();

const correctingOpen = ref(false);
const correcting = computed(() => {
    const options = props.history.correction;
    const event = props.history.events.find(
        (item) => item.id === options?.event_id,
    );

    return options && event ? { options, event } : undefined;
});

const heading = ref<HTMLElement>();
const addingNote = ref(false);
const form = useForm({ note: '' });

function saveNote(): void {
    form.post(note(props.application.id).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            form.reset();
            void closeNote();
        },
    });
}

/** The field is gone, so say where the keyboard goes next. */
async function closeNote(): Promise<void> {
    addingNote.value = false;
    form.clearErrors();
    await nextTick();
    heading.value?.focus();
}

function title(event: ApplicationEvent): string {
    const state = t(`applications.state.${event.to_state}`);

    return {
        change: state,
        correction: t('applications.history.correction', { state }),
        undo: t('applications.history.undo', { state }),
        note: t('applications.history.note'),
    }[event.kind];
}

function details(event: ApplicationEvent): string[] {
    return [
        event.sent_via && t(`applications.sent_via.${event.sent_via}`),
        event.interview_at &&
            t('applications.interview_on', {
                time: formatMoment(event.interview_at),
            }),
        (event.kind === 'change' || event.kind === 'correction') &&
            t('applications.history.day', {
                day: formatDay(dayOf(event.occurred_at)),
            }),
    ].filter((line) => typeof line === 'string');
}
</script>

<template>
    <section
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="history"
        data-test="history"
    >
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <h3
                id="history"
                ref="heading"
                tabindex="-1"
                class="text-base font-medium outline-none"
            >
                {{ t('applications.history') }}
            </h3>
            <Button
                v-if="!addingNote"
                variant="outline"
                size="sm"
                @click="addingNote = true"
                >{{ t('applications.history.add_note') }}</Button
            >
        </div>

        <form
            v-if="addingNote"
            class="mb-6 grid gap-2"
            @submit.prevent="saveNote"
        >
            <Label for="application-note">{{
                t('applications.status.field.note')
            }}</Label>
            <Textarea
                id="application-note"
                v-model="form.note"
                autofocus
                rows="3"
                maxlength="2000"
                required
                :aria-invalid="Boolean(form.errors.note)"
                aria-describedby="application-note-error"
            />
            <InputError
                id="application-note-error"
                role="alert"
                :message="form.errors.note"
            />
            <div class="flex gap-2">
                <Button type="submit" size="sm" :disabled="form.processing">{{
                    t('common.save')
                }}</Button>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    @click="closeNote"
                    >{{ t('common.cancel') }}</Button
                >
            </div>
        </form>

        <StatusDialog
            v-if="correcting"
            v-model:open="correctingOpen"
            :application="application"
            :correcting="correcting"
            @opener-gone="heading?.focus()"
        />

        <ol class="space-y-4">
            <li
                v-for="event in history.events"
                :key="event.id"
                class="border-l-2 pl-4"
                data-test="event"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="font-medium"
                        :class="{
                            'text-muted-foreground line-through':
                                event.corrected,
                        }"
                        >{{ title(event) }}</span
                    >
                    <Badge v-if="event.corrected" variant="outline">{{
                        t('applications.history.corrected')
                    }}</Badge>
                    <Button
                        v-if="event.id === correcting?.event.id"
                        variant="outline"
                        size="sm"
                        data-test="correct"
                        @click="correctingOpen = true"
                        >{{ t('applications.status.correct') }}</Button
                    >
                </div>
                <p v-if="details(event).length > 0">
                    {{ details(event).join(' · ') }}
                </p>
                <p v-if="event.note" class="mt-1 whitespace-pre-line">
                    {{ event.note }}
                </p>
                <p class="mt-1 text-xs text-muted-foreground">
                    {{
                        t('applications.history.recorded', {
                            time: formatMoment(event.recorded_at),
                        })
                    }}
                    {{ t(`applications.history.source.${event.source}`) }}
                </p>
            </li>
        </ol>
    </section>
</template>
