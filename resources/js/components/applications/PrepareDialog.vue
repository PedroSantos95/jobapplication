<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleAlert, Sparkles } from '@lucide/vue';
import { ref, watch } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { canAsk, draftLanguages } from '@/lib/applications';
import type { DraftLanguage, Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { show as profile } from '@/routes/career-profile';
import { index as helpers } from '@/routes/helpers';

const props = defineProps<{
    title: string;
    description: string;
    /** Where the request goes. */
    url: string;
    language: DraftLanguage;
    readiness: Readiness;
    /** Whether to ask what to change in the version there is. */
    canRequest?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const language = ref<string>(props.language);
const request = ref('');
const processing = ref(false);

watch(open, (now) => {
    if (now) {
        language.value = props.language;
        request.value = '';
    }
});

function submit(): void {
    router.post(
        props.url,
        {
            language: language.value,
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

            <Alert v-if="readiness.missing.length > 0" data-test="not-ready">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('applications.missing_title')
                }}</AlertTitle>
                <AlertDescription>
                    <ul class="list-disc space-y-1 pl-4">
                        <li v-for="item in readiness.missing" :key="item">
                            {{ t(`career_profile.missing.${item}`) }}
                        </li>
                    </ul>
                    <Button variant="outline" size="sm" class="mt-2" as-child>
                        <Link :href="profile()">{{
                            t('applications.open_profile')
                        }}</Link>
                    </Button>
                </AlertDescription>
            </Alert>

            <Alert v-if="readiness.helper === 'none'" data-test="no-helper">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('applications.no_helper_title')
                }}</AlertTitle>
                <AlertDescription>
                    <p>{{ t('applications.no_helper_description') }}</p>
                    <Button variant="outline" size="sm" class="mt-2" as-child>
                        <Link :href="helpers()">{{
                            t('applications.open_helper')
                        }}</Link>
                    </Button>
                </AlertDescription>
            </Alert>

            <form
                v-if="canAsk(readiness)"
                id="prepare-application"
                class="space-y-4"
                @submit.prevent="submit"
            >
                <Alert
                    v-if="readiness.helper === 'away'"
                    data-test="helper-away"
                >
                    <CircleAlert />
                    <AlertDescription class="text-foreground">{{
                        t('applications.helper_away')
                    }}</AlertDescription>
                </Alert>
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
