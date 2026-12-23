<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Sparkles } from '@lucide/vue';
import { ref, watch } from 'vue';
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
import { Textarea } from '@/components/ui/textarea';
import type { AiChoice, AiName } from '@/lib/ai';
import { canAsk, draftLanguages } from '@/lib/applications';
import type { DraftLanguage, Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';

const props = defineProps<{
    title: string;
    description: string;
    /** Where the request goes. */
    url: string;
    language: DraftLanguage;
    readiness: Readiness;
    ai: AiChoice;
    /** Whether to ask what to change in the version there is. */
    canRequest?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const language = ref<string>(props.language);
const chosenAi = ref<AiName>(props.ai.default);
const request = ref('');
const processing = ref(false);

watch(open, (now) => {
    if (now) {
        language.value = props.language;
        chosenAi.value = props.ai.default;
        request.value = '';
    }
});

function submit(): void {
    router.post(
        props.url,
        {
            language: language.value,
            ai: chosenAi.value,
            ...(props.canRequest ? { request: request.value } : {}),
        },
        {
            onStart: () => (processing.value = true),
            onFinish: () => {
                processing.value = false;
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>

            <ReadinessAlerts :readiness="readiness" />

            <form
                v-if="canAsk(readiness)"
                id="prepare-application"
                class="space-y-4"
                @submit.prevent="submit"
            >
                <div v-if="canRequest" class="grid gap-2">
                    <Label for="draft-request">{{
                        t('applications.field.request')
                    }}</Label>
                    <Textarea
                        id="draft-request"
                        v-model="request"
                        rows="2"
                        maxlength="300"
                        aria-describedby="draft-request-help"
                    />
                    <p
                        id="draft-request-help"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t('applications.request_help') }}
                    </p>
                </div>
                <div class="grid gap-2">
                    <Label for="draft-language">{{
                        t('applications.field.language')
                    }}</Label>
                    <OptionSelect
                        id="draft-language"
                        v-model="language"
                        :options="draftLanguages"
                        aria-describedby="draft-language-help"
                    />
                    <p
                        id="draft-language-help"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t('applications.language_help') }}
                    </p>
                </div>
                <AiSelect id="draft-ai" v-model="chosenAi" :ai="ai" />
            </form>

            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    v-if="canAsk(readiness)"
                    type="submit"
                    form="prepare-application"
                    :disabled="processing"
                >
                    <Sparkles />
                    {{ title }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
