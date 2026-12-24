<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Sparkles } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AiSelect from '@/components/AiSelect.vue';
import ReadinessAlerts from '@/components/applications/ReadinessAlerts.vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { aiWords } from '@/lib/ai';
import type { AiChoice, AiName } from '@/lib/ai';
import { canAsk, draftLanguages } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { splitJobs } from '@/lib/batches';
import { t } from '@/lib/i18n';
import type { ListedJob } from '@/lib/jobs';
import { store } from '@/routes/batches';

const props = defineProps<{
    /** In the order they are written. */
    jobs: ListedJob[];
    readiness: Readiness;
    ai: AiChoice;
}>();

const open = defineModel<boolean>('open', { required: true });

const ofAdvert = 'advert';
const languages = [
    { value: ofAdvert, label: t('batches.language_of_advert') },
    ...draftLanguages,
];
const language = ref<string>(ofAdvert);
const chosenAi = ref<AiName>(props.ai.default);
const processing = ref(false);
/** The same while the dialog is open, so a repeated request makes one batch. */
const key = ref('');

watch(open, (now) => {
    if (now) {
        language.value = ofAdvert;
        chosenAi.value = props.ai.default;
        key.value = crypto.randomUUID();
    }
});

const split = computed(() => splitJobs(props.jobs));
const count = computed(() => split.value.ready.length);

function submit(): void {
    router.post(
        store().url,
        {
            key: key.value,
            // Also those left out, so the batch says why.
            jobs: props.jobs.map((job) => job.id),
            language: language.value === ofAdvert ? null : language.value,
            ai: chosenAi.value,
        },
        {
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90dvh] overflow-y-auto wrap-anywhere">
            <DialogHeader>
                <DialogTitle>{{ t('batches.prepare') }}</DialogTitle>
                <DialogDescription>{{
                    t('batches.prepare_description')
                }}</DialogDescription>
            </DialogHeader>

            <ReadinessAlerts :readiness="readiness" />

            <form
                v-if="canAsk(readiness)"
                id="prepare-batch"
                class="space-y-4"
                @submit.prevent="submit"
            >
                <p class="text-sm font-medium" data-test="plan-use">
                    {{
                        count === 0
                            ? t('batches.nothing_to_prepare')
                            : count === 1
                              ? t('batches.plan_use_one', aiWords(chosenAi))
                              : t('batches.plan_use', {
                                    ...aiWords(chosenAi),
                                    count,
                                })
                    }}
                </p>
                <div
                    v-if="split.leftOut.length > 0"
                    class="text-sm"
                    data-test="left-out"
                >
                    <p>{{ t('batches.left_out_title') }}</p>
                    <ul class="mt-1 list-disc space-y-1 pl-4">
                        <li
                            v-for="{ job, reason } in split.leftOut"
                            :key="job.id"
                        >
                            {{ job.title }} ·
                            <span class="text-muted-foreground">{{
                                t(`batches.left_out.${reason}`)
                            }}</span>
                        </li>
                    </ul>
                </div>
                <template v-if="count > 0">
                    <div class="grid gap-2">
                        <Label for="batch-language">{{
                            t('applications.field.language')
                        }}</Label>
                        <OptionSelect
                            id="batch-language"
                            v-model="language"
                            :options="languages"
                        />
                    </div>
                    <AiSelect id="batch-ai" v-model="chosenAi" :ai="ai" />
                </template>
            </form>

            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    v-if="canAsk(readiness) && count > 0"
                    type="submit"
                    form="prepare-batch"
                    :disabled="processing"
                    data-test="prepare-batch"
                >
                    <Sparkles />
                    {{
                        count === 1
                            ? t('batches.prepare_one')
                            : t('batches.prepare_count', { count })
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
