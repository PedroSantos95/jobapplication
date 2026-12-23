<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { MessageSquareText, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { answerText } from '@/lib/linkedInApply';
import type { FormAnswer } from '@/lib/linkedInApply';
import { destroy, index } from '@/routes/saved-answers';
import { index as settings } from '@/routes/settings';

defineProps<{
    answers: (Pick<FormAnswer, 'question' | 'kind' | 'values'> & {
        id: number;
        updated_at: string;
    })[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('saved_answers.title'), href: index() },
        ],
    },
});

const processing = ref(false);

function remove(id: number): void {
    router.delete(destroy(id).url, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
    });
}
</script>

<template>
    <Head :title="t('saved_answers.title')" />

    <EmptyPage
        v-if="answers.length === 0"
        :title="t('saved_answers.title')"
        :empty-title="t('saved_answers.empty_title')"
        :empty-description="t('saved_answers.empty_description')"
        :icon="MessageSquareText"
    />

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('saved_answers.title')"
            :description="t('saved_answers.description')"
        />

        <ul class="divide-y rounded-xl border">
            <li
                v-for="answer in answers"
                :key="answer.id"
                class="flex items-start justify-between gap-4 p-4 wrap-anywhere"
                data-test="answer"
            >
                <div class="min-w-0 space-y-1">
                    <h3
                        class="text-sm whitespace-pre-line text-muted-foreground"
                    >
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
                <Button
                    variant="ghost"
                    size="icon"
                    class="shrink-0"
                    :disabled="processing"
                    :aria-label="
                        t('saved_answers.delete_named', {
                            question: answer.question,
                        })
                    "
                    @click="remove(answer.id)"
                >
                    <Trash2 />
                </Button>
            </li>
        </ul>
    </div>
</template>
