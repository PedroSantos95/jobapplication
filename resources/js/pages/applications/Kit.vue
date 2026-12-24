<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref } from 'vue';
import AnswerDialog from '@/components/answers/AnswerDialog.vue';
import AnswerList from '@/components/answers/AnswerList.vue';
import DraftFiles from '@/components/applications/DraftFiles.vue';
import FormFactsList from '@/components/applications/FormFacts.vue';
import FormLink from '@/components/applications/FormLink.vue';
import SentQuestion from '@/components/applications/SentQuestion.vue';
import CopyButton from '@/components/CopyButton.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import type { sentVia } from '@/lib/applications';
import { t } from '@/lib/i18n';
import type { FormFacts } from '@/lib/kit';
import type { SavedAnswer } from '@/lib/savedAnswers';
import { index, show } from '@/routes/applications';

defineProps<{
    application: {
        id: number;
        job_title: string;
        job_company: string;
        /** Null when there is no link that is safe to open. */
        form_url: string | null;
        last_change: number | null;
    };
    /** Whether the person went to the form, so they may have sent it. */
    opened: boolean;
    sent_via: (typeof sentVia)[number];
    version: number;
    letter: string;
    facts: FormFacts;
    answers: SavedAnswer[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});

const adding = ref(false);
</script>

<template>
    <Head :title="t('kit.title')" />

    <div class="w-full max-w-3xl space-y-6 px-4 py-6 wrap-anywhere">
        <Heading
            :title="t('kit.title')"
            :description="`${application.job_title}, ${application.job_company}`"
        />

        <SentQuestion
            v-if="opened"
            :application-id="application.id"
            :seen="application.last_change"
            :via="sent_via"
        />

        <FormLink
            :application-id="application.id"
            :url="application.form_url"
        />

        <DraftFiles
            :application-id="application.id"
            :version="version"
            approved
        />

        <FormFactsList :facts="facts" />

        <section class="space-y-4" aria-labelledby="kit-answers">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 id="kit-answers" class="text-base font-medium">
                    {{ t('saved_answers.title') }}
                </h3>
                <Button
                    variant="outline"
                    size="sm"
                    data-test="add-answer"
                    @click="adding = true"
                >
                    <Plus />
                    {{ t('saved_answers.add') }}
                </Button>
            </div>
            <AnswerList v-if="answers.length > 0" :answers="answers" />
            <p v-else class="text-sm text-muted-foreground">
                {{ t('kit.no_answers') }}
            </p>
            <AnswerDialog v-model:open="adding" />
        </section>

        <section
            class="rounded-xl border p-4 text-sm"
            aria-labelledby="kit-letter"
            data-test="letter"
        >
            <div class="mb-4 flex items-center justify-between gap-2">
                <h3 id="kit-letter" class="text-base font-medium">
                    {{ t('applications.part.letter') }}
                </h3>
                <CopyButton
                    :text="letter"
                    :name="t('applications.part.letter')"
                />
            </div>
            <p class="leading-relaxed whitespace-pre-line">{{ letter }}</p>
        </section>

        <Button variant="outline" as-child>
            <Link :href="show(application.id)">{{ t('common.back') }}</Link>
        </Button>
    </div>
</template>
