<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Pencil, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import AnswerDialog from '@/components/answers/AnswerDialog.vue';
import CopyButton from '@/components/CopyButton.vue';
import { Button } from '@/components/ui/button';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { answerText } from '@/lib/linkedInApply';
import type { SavedAnswer } from '@/lib/savedAnswers';
import { destroy } from '@/routes/saved-answers';

defineProps<{ answers: SavedAnswer[] }>();

const processing = ref(false);
const changing = ref(false);
const chosen = ref<SavedAnswer>();

function change(answer: SavedAnswer): void {
    chosen.value = answer;
    changing.value = true;
}

function remove(id: number): void {
    router.delete(destroy(id).url, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
    });
}
</script>

<template>
    <ul class="divide-y rounded-xl border">
        <li
            v-for="answer in answers"
            :key="answer.id"
            class="space-y-3 p-4 wrap-anywhere"
            data-test="answer"
        >
            <div class="space-y-1">
                <h3 class="text-sm whitespace-pre-line text-muted-foreground">
                    {{ answer.question }}
                </h3>
                <p class="font-medium whitespace-pre-line">
                    {{ answerText(answer) }}
                </p>
                <p class="text-sm text-muted-foreground">
                    {{
                        t('saved_answers.saved_at', {
                            time: formatMoment(answer.updated_at),
                        })
                    }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <CopyButton
                    :text="answerText(answer)"
                    :name="answer.question"
                />
                <Button
                    variant="ghost"
                    size="sm"
                    :aria-label="
                        t('saved_answers.edit_named', {
                            question: answer.question,
                        })
                    "
                    @click="change(answer)"
                >
                    <Pencil />
                    {{ t('applications.edit') }}
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    :disabled="processing"
                    :aria-label="
                        t('saved_answers.delete_named', {
                            question: answer.question,
                        })
                    "
                    @click="remove(answer.id)"
                >
                    <Trash2 />
                    {{ t('saved_answers.delete') }}
                </Button>
            </div>
        </li>
    </ul>
    <AnswerDialog v-model:open="changing" :answer="chosen" />
</template>
