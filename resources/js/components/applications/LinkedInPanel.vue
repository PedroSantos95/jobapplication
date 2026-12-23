<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleAlert, Send } from '@lucide/vue';
import { computed, ref } from 'vue';
import FormQuestions from '@/components/applications/FormQuestions.vue';
import FormSummary from '@/components/applications/FormSummary.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { stoppedReason } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { stageOf } from '@/lib/linkedInApply';
import type { LinkedInSubmission } from '@/lib/linkedInApply';
import { show as linkedInSettings } from '@/routes/linkedin';
import { confirm, destroy, store } from '@/routes/linkedin-submissions';
import { index as savedAnswers } from '@/routes/saved-answers';

const props = defineProps<{
    applicationId: number;
    submission: LinkedInSubmission;
    /** The approved version, whose files are sent. */
    version: number;
}>();

const processing = ref(false);
const stage = computed(() => stageOf(props.submission));
const working = computed(
    () => stage.value === 'queued' || stage.value === 'running',
);
const limitReached = computed(
    () => props.submission.limit.used >= props.submission.limit.per_day,
);

/** Why the last visit did not get to the end. */
const problem = computed(() => {
    const { outcome, visit } = props.submission;

    switch (outcome) {
        case 'job_closed':
        case 'already_applied':
        case 'no_easy_apply':
        case 'unsupported_form':
            return t(`linkedin_apply.outcome.${outcome}`);
        default:
            return stoppedReason(visit && { ...visit, ai_provider: null });
    }
});

const options = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};
</script>

<template>
    <section
        id="linkedin"
        tabindex="-1"
        class="space-y-4 rounded-xl border p-4 text-sm outline-none"
        aria-labelledby="linkedin-title"
        data-test="linkedin"
    >
        <h3 id="linkedin-title" class="text-base font-medium">
            {{ t('linkedin_apply.title') }}
        </h3>

        <div aria-live="polite" class="space-y-4 empty:hidden">
            <p
                v-if="working"
                class="flex items-start gap-2"
                data-test="linkedin-working"
            >
                <Spinner class="mt-0.5" />
                {{ t(`linkedin_apply.${stage as 'queued' | 'running'}`) }}
            </p>
            <Alert v-else-if="problem" data-test="linkedin-problem">
                <CircleAlert />
                <AlertDescription class="text-foreground">{{
                    problem
                }}</AlertDescription>
            </Alert>
        </div>

        <p v-if="!submission.available" data-test="linkedin-unavailable">
            {{ t('linkedin_apply.not_connected') }}
            <Link
                :href="linkedInSettings()"
                class="font-medium underline underline-offset-4"
                >{{ t('linkedin_apply.open_settings') }}</Link
            >
        </p>

        <template v-if="working">
            <p class="text-muted-foreground">
                {{ t('linkedin_apply.leave_window') }}
            </p>
            <Button
                variant="outline"
                :disabled="processing"
                @click="router.delete(destroy(applicationId).url, options)"
                >{{ t('common.cancel') }}</Button
            >
        </template>

        <template v-else-if="stage === 'questions' && submission.visit">
            <p>{{ t('linkedin_apply.questions_help') }}</p>
            <FormQuestions
                :key="submission.visit.id"
                :application-id="applicationId"
                :visit="submission.visit.id"
                :questions="submission.questions"
                :disabled="!submission.available"
            />
        </template>

        <template v-else-if="stage === 'review' && submission.form">
            <p>{{ t('linkedin_apply.review_help') }}</p>
            <FormSummary :form="submission.form" :version="version" />
            <div class="flex flex-wrap gap-2">
                <Button
                    :disabled="processing || !submission.available"
                    data-test="linkedin-confirm"
                    @click="
                        router.post(
                            confirm(applicationId).url,
                            { form_hash: submission.form_hash },
                            options,
                        )
                    "
                >
                    <Send />
                    {{ t('linkedin_apply.confirm') }}
                </Button>
                <Button
                    variant="outline"
                    :disabled="processing"
                    @click="router.delete(destroy(applicationId).url, options)"
                    >{{ t('linkedin_apply.discard') }}</Button
                >
            </div>
            <p class="text-muted-foreground">
                {{ t('linkedin_apply.discard_help') }}
                <Link
                    :href="savedAnswers()"
                    class="font-medium text-foreground underline underline-offset-4"
                    >{{ t('saved_answers.title') }}</Link
                >
            </p>
        </template>

        <template v-else>
            <p>
                {{
                    t(
                        submission.send_without_review
                            ? 'linkedin_apply.help_direct'
                            : 'linkedin_apply.help',
                    )
                }}
            </p>
            <Button
                :disabled="processing || !submission.available"
                data-test="linkedin-start"
                @click="router.post(store(applicationId).url, {}, options)"
            >
                <Send />
                {{ t('linkedin_apply.start') }}
            </Button>
        </template>

        <p class="text-muted-foreground" data-test="linkedin-limit">
            {{
                t('linkedin_apply.limit', {
                    used: submission.limit.used,
                    max: submission.limit.per_day,
                })
            }}
            <template v-if="limitReached">{{
                t('linkedin_search.limit_reached')
            }}</template>
        </p>
    </section>
</template>
