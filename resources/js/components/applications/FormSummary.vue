<script setup lang="ts">
import { t } from '@/lib/i18n';
import { answerText } from '@/lib/linkedInApply';
import type { FilledForm } from '@/lib/linkedInApply';

defineProps<{ form: FilledForm; version?: number }>();
</script>

<template>
    <dl class="divide-y rounded-lg border">
        <div class="space-y-1 p-3">
            <dt class="text-muted-foreground">
                {{ t('linkedin_apply.files') }}
            </dt>
            <dd class="font-medium">
                {{
                    form.files
                        .map((file) => t(`linkedin_apply.file.${file}`))
                        .join(', ')
                }}
                <template v-if="version !== undefined"
                    >({{ t('applications.version', { version }) }})</template
                >
            </dd>
        </div>
        <div
            v-for="(field, index) in form.fields"
            :key="index"
            class="space-y-1 p-3"
            data-test="field"
        >
            <dt class="whitespace-pre-line text-muted-foreground">
                {{ field.question }}
            </dt>
            <dd class="font-medium whitespace-pre-line">
                {{ answerText(field) }}
            </dd>
            <dd
                v-if="field.source !== 'blank'"
                class="text-xs text-muted-foreground"
            >
                {{ t(`linkedin_apply.source.${field.source}`) }}
            </dd>
        </div>
    </dl>
</template>
