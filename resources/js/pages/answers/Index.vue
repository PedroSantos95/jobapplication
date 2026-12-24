<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { MessageSquareText, Plus } from '@lucide/vue';
import { ref } from 'vue';
import AnswerDialog from '@/components/answers/AnswerDialog.vue';
import AnswerList from '@/components/answers/AnswerList.vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import type { SavedAnswer } from '@/lib/savedAnswers';
import { index } from '@/routes/saved-answers';
import { index as settings } from '@/routes/settings';

defineProps<{ answers: SavedAnswer[] }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('saved_answers.title'), href: index() },
        ],
    },
});

const adding = ref(false);
</script>

<template>
    <Head :title="t('saved_answers.title')" />

    <EmptyPage
        v-if="answers.length === 0"
        :title="t('saved_answers.title')"
        :empty-title="t('saved_answers.empty_title')"
        :empty-description="t('saved_answers.empty_description')"
        :icon="MessageSquareText"
    >
        <Button class="mt-4" data-test="add-answer" @click="adding = true">
            <Plus />
            {{ t('saved_answers.add') }}
        </Button>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('saved_answers.title')"
            :description="t('saved_answers.description')"
        />
        <Button class="mb-6" data-test="add-answer" @click="adding = true">
            <Plus />
            {{ t('saved_answers.add') }}
        </Button>
        <AnswerList :answers="answers" />
    </div>

    <AnswerDialog v-model:open="adding" />
</template>
