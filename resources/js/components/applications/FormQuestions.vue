<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { t } from '@/lib/i18n';
import { answerText, answerValues, emptyAnswer } from '@/lib/linkedInApply';
import type { FormQuestion } from '@/lib/linkedInApply';
import { answer } from '@/routes/linkedin-submissions';

const props = defineProps<{
    applicationId: number;
    /** The visit that found these questions. */
    visit: string;
    questions: FormQuestion[];
    disabled: boolean;
}>();

const form = useForm({ answers: props.questions.map(emptyAnswer) });
const errors = computed(() => form.errors as Record<string, string>);

/** The server names the answer, or one value of it. */
const errorOf = (index: number) =>
    Object.entries(errors.value).find(([name]) =>
        name.startsWith(`answers.${index}.`),
    )?.[1];

function send(): void {
    form.transform(({ answers }) => ({
        visit: props.visit,
        answers: answers.map((draft, index) => ({
            values: answerValues(props.questions[index]!, draft),
            save: draft.save,
        })),
    })).post(answer(props.applicationId).url, { preserveScroll: true });
}
</script>

<template>
    <form class="space-y-6" data-test="questions" @submit.prevent="send">
        <component
            :is="question.kind === 'multiple' ? 'fieldset' : 'div'"
            v-for="(question, index) in questions"
            :key="index"
            class="space-y-2"
            data-test="question"
        >
            <template v-if="question.kind === 'agreement'">
                <div class="flex items-start gap-2">
                    <Checkbox
                        :id="`answer-${index}`"
                        v-model="form.answers[index]!.agreed"
                        class="mt-0.5"
                        :aria-invalid="errorOf(index) !== undefined"
                    />
                    <Label
                        :for="`answer-${index}`"
                        class="leading-normal whitespace-pre-line"
                        >{{ question.question }}</Label
                    >
                </div>
            </template>
            <template v-else>
                <component
                    :is="question.kind === 'multiple' ? 'legend' : Label"
                    :for="
                        question.kind === 'multiple'
                            ? undefined
                            : `answer-${index}`
                    "
                    class="text-sm leading-normal font-medium whitespace-pre-line"
                    >{{ question.question }}</component
                >
                <OptionSelect
                    v-if="question.kind === 'choice'"
                    :id="`answer-${index}`"
                    v-model="form.answers[index]!.option"
                    :options="
                        question.options.map((label, position) => ({
                            value: String(position),
                            label,
                        }))
                    "
                    :clearable="!question.required"
                    :placeholder="t('linkedin_apply.choose')"
                    :aria-invalid="errorOf(index) !== undefined"
                />
                <template v-else-if="question.kind === 'multiple'">
                    <div
                        v-for="(option, position) in question.options"
                        :key="position"
                        class="flex items-start gap-2"
                    >
                        <Checkbox
                            :id="`answer-${index}-${position}`"
                            v-model="form.answers[index]!.options[position]"
                            class="mt-0.5"
                        />
                        <Label
                            :for="`answer-${index}-${position}`"
                            class="leading-normal font-normal"
                            >{{ option }}</Label
                        >
                    </div>
                </template>
                <Input
                    v-else-if="
                        question.kind === 'number' ||
                        (question.max_length ?? 1000) <= 200
                    "
                    :id="`answer-${index}`"
                    v-model="form.answers[index]!.text"
                    :inputmode="
                        question.kind === 'number' ? 'decimal' : undefined
                    "
                    :maxlength="question.max_length ?? undefined"
                    :required="question.required"
                    :aria-invalid="errorOf(index) !== undefined"
                />
                <Textarea
                    v-else
                    :id="`answer-${index}`"
                    v-model="form.answers[index]!.text"
                    :maxlength="question.max_length ?? 4000"
                    :required="question.required"
                    :aria-invalid="errorOf(index) !== undefined"
                />
            </template>

            <p v-if="question.refused" class="text-sm font-medium">
                {{ t('linkedin_apply.answer_refused') }}
            </p>
            <p v-if="!question.required" class="text-sm text-muted-foreground">
                {{ t('linkedin_apply.optional') }}
            </p>
            <p
                v-if="question.suggestion.length > 0"
                class="text-sm text-muted-foreground"
            >
                {{
                    t('linkedin_apply.suggestion', {
                        value: answerText({
                            kind: question.kind,
                            values: question.suggestion,
                        }),
                    })
                }}
            </p>
            <InputError :message="errorOf(index)" />

            <div
                v-if="question.kind !== 'agreement'"
                class="flex items-start gap-2"
            >
                <Checkbox
                    :id="`save-${index}`"
                    v-model="form.answers[index]!.save"
                    class="mt-0.5"
                    :aria-describedby="`answer-${index}`"
                />
                <Label
                    :for="`save-${index}`"
                    class="leading-normal font-normal"
                    >{{ t('linkedin_apply.save_answer') }}</Label
                >
            </div>
        </component>

        <Button :disabled="disabled || form.processing">{{
            t('linkedin_apply.send_answers')
        }}</Button>
    </form>
</template>
