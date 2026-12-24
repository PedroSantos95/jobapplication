<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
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
import { t } from '@/lib/i18n';
import { toAnswerText, toAnswerValues } from '@/lib/savedAnswers';
import type { SavedAnswer } from '@/lib/savedAnswers';
import { store, update } from '@/routes/saved-answers';

/** Without an answer it writes a new one. */
const props = defineProps<{ answer?: SavedAnswer }>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({ question: '', text: '' });
const kind = computed(() => props.answer?.kind ?? 'text');
/** The server names the answer, or one value of it. */
const answerError = computed(
    () =>
        Object.entries(form.errors as Record<string, string>).find(([name]) =>
            name.startsWith('values'),
        )?.[1],
);

watch(open, (now) => {
    if (now) {
        form.clearErrors();
        form.question = props.answer?.question ?? '';
        form.text = props.answer ? toAnswerText(props.answer) : '';
    }
});

function save(): void {
    form.transform(({ question, text }) => ({
        question,
        values: toAnswerValues(kind.value, text),
    })).submit(props.answer ? update(props.answer.id) : store(), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent>
            <DialogHeader>
                <DialogTitle>{{
                    t(answer ? 'saved_answers.edit' : 'saved_answers.add')
                }}</DialogTitle>
                <DialogDescription>{{
                    t('saved_answers.dialog_description')
                }}</DialogDescription>
            </DialogHeader>

            <form
                id="saved-answer"
                class="space-y-4"
                novalidate
                @submit.prevent="save"
            >
                <div class="grid gap-2">
                    <Label for="answer-question">{{
                        t('saved_answers.field.question')
                    }}</Label>
                    <Textarea
                        id="answer-question"
                        v-model="form.question"
                        rows="2"
                        maxlength="1000"
                        :aria-invalid="Boolean(form.errors.question)"
                        aria-describedby="answer-question-error"
                    />
                    <InputError
                        id="answer-question-error"
                        role="alert"
                        :message="form.errors.question"
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="answer-text">{{
                        t('saved_answers.field.answer')
                    }}</Label>
                    <Input
                        v-if="kind === 'number' || kind === 'choice'"
                        id="answer-text"
                        v-model="form.text"
                        :inputmode="kind === 'number' ? 'decimal' : undefined"
                        maxlength="4000"
                        :aria-invalid="answerError !== undefined"
                        aria-describedby="answer-text-help answer-text-error"
                    />
                    <Textarea
                        v-else
                        id="answer-text"
                        v-model="form.text"
                        rows="5"
                        :maxlength="kind === 'text' ? 4000 : undefined"
                        :aria-invalid="answerError !== undefined"
                        aria-describedby="answer-text-help answer-text-error"
                    />
                    <p
                        v-if="kind === 'choice' || kind === 'multiple'"
                        id="answer-text-help"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t(`saved_answers.help_${kind}`) }}
                    </p>
                    <InputError
                        id="answer-text-error"
                        role="alert"
                        :message="answerError"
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
                    form="saved-answer"
                    :disabled="form.processing"
                    >{{ t('common.save') }}</Button
                >
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>
</template>
