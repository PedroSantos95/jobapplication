<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { CircleAlert, FileUp, Sparkles } from '@lucide/vue';
import { computed, ref } from 'vue';
import AiSelect from '@/components/AiSelect.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { AiChoice, AiName } from '@/lib/ai';
import type { Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { store } from '@/routes/career-imports';
import { index as helpers } from '@/routes/helpers';

const props = defineProps<{
    helper: Readiness['helper'];
    ai: AiChoice;
    maxKilobytes: number;
    maxMegabytes: string;
}>();

const form = useForm<{ cv: File | null; text: string; ai: AiName }>({
    cv: null,
    text: '',
    ai: props.ai.default,
});
const pasting = ref(false);

// Every problem with a file can be solved by pasting the text.
const showText = computed(() => pasting.value || Boolean(form.errors.cv));

function choose(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;

    form.clearErrors();
    form.cv = file;

    // The server would refuse it only after the whole upload.
    if (file && file.size > props.maxKilobytes * 1024) {
        form.setError(
            'cv',
            t('career_import.too_big', { size: props.maxMegabytes }),
        );
    }
}

function submit(): void {
    if (form.cv && form.cv.size > props.maxKilobytes * 1024 && !form.text) {
        return;
    }

    // Pasted text wins: it is what the person did about a file that failed.
    form.transform(({ cv, text, ai }) =>
        text.trim() ? { text, ai } : { cv, ai },
    ).post(store().url, { forceFormData: true, preserveScroll: true });
}
</script>

<template>
    <Alert v-if="helper === 'none'" data-test="no-helper">
        <CircleAlert />
        <AlertTitle class="line-clamp-none">{{
            t('applications.no_helper_title')
        }}</AlertTitle>
        <AlertDescription>
            <p>{{ t('career_import.no_helper') }}</p>
            <Button variant="outline" size="sm" class="mt-2" as-child>
                <Link :href="helpers()">{{
                    t('applications.open_helper')
                }}</Link>
            </Button>
        </AlertDescription>
    </Alert>

    <form
        v-else
        class="grid max-w-xl gap-6"
        novalidate
        @submit.prevent="submit"
    >
        <Alert v-if="helper === 'away'" data-test="helper-away">
            <CircleAlert />
            <AlertDescription class="text-foreground">{{
                t('applications.helper_away')
            }}</AlertDescription>
        </Alert>

        <div class="grid gap-2">
            <span id="cv-label" class="text-sm leading-none font-medium">{{
                t('career_import.file')
            }}</span>
            <!-- The browser writes its own button in its own language. -->
            <input
                id="cv"
                type="file"
                class="peer sr-only"
                aria-labelledby="cv-label cv-choose"
                accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                :aria-invalid="Boolean(form.errors.cv)"
                :aria-describedby="form.errors.cv ? 'cv-error' : 'cv-help'"
                @change="choose"
            />
            <Label
                id="cv-choose"
                for="cv"
                class="min-h-11 cursor-pointer rounded-md border border-input px-3 py-2 wrap-anywhere peer-focus-visible:border-ring peer-focus-visible:ring-[3px] peer-focus-visible:ring-ring/50 peer-aria-invalid:border-destructive"
            >
                <FileUp class="size-4 shrink-0" />
                {{ form.cv?.name ?? t('career_import.choose_file') }}
            </Label>
            <InputError id="cv-error" :message="form.errors.cv" />
            <p id="cv-help" class="text-xs text-muted-foreground">
                {{ t('career_import.file_help', { size: maxMegabytes }) }}
            </p>
        </div>

        <div v-if="showText" class="grid gap-2">
            <Label for="cv-text">{{ t('career_import.text') }}</Label>
            <Textarea
                id="cv-text"
                v-model="form.text"
                class="max-h-96 min-h-48"
                :aria-invalid="Boolean(form.errors.text)"
                :aria-describedby="
                    form.errors.text ? 'cv-text-error' : 'cv-text-help'
                "
            />
            <InputError
                id="cv-text-error"
                :message="form.errors.cv ? undefined : form.errors.text"
            />
            <p id="cv-text-help" class="text-xs text-muted-foreground">
                {{ t('career_import.text_help') }}
            </p>
        </div>

        <AiSelect id="import-ai" v-model="form.ai" :ai="ai" />

        <div class="flex flex-wrap gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                <Sparkles v-else />
                {{
                    form.processing
                        ? t('career_import.reading_file')
                        : t('career_import.start')
                }}
            </Button>
            <Button
                v-if="!showText"
                type="button"
                variant="outline"
                @click="pasting = true"
                >{{ t('career_import.paste') }}</Button
            >
        </div>
    </form>
</template>
