<script setup lang="ts">
import type { DraftChecks } from '@/lib/applications';
import { t } from '@/lib/i18n';

defineProps<{ missingRequirements: string[]; checks: DraftChecks }>();
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4 text-sm"
        aria-labelledby="draft-checks"
        data-test="draft-checks"
    >
        <h3 id="draft-checks" class="text-base font-medium">
            {{ t('applications.checks') }}
        </h3>

        <div v-if="checks.numbers.length > 0" data-test="flagged-numbers">
            <h4 class="font-medium">{{ t('applications.numbers') }}</h4>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                <li v-for="(item, index) in checks.numbers" :key="index">
                    <strong>{{ item.number }}</strong>
                    ({{ t(`applications.part.${item.part}`) }}): «{{
                        item.text
                    }}»
                    <span v-if="item.in_advert" class="text-muted-foreground">{{
                        t('applications.number_in_advert')
                    }}</span>
                </li>
            </ul>
        </div>

        <div data-test="missing-requirements">
            <template v-if="missingRequirements.length > 0">
                <h4 class="font-medium">
                    {{ t('applications.missing_requirements') }}
                </h4>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    <li
                        v-for="(item, index) in missingRequirements"
                        :key="index"
                    >
                        {{ item }}
                    </li>
                </ul>
            </template>
            <p v-else>{{ t('applications.nothing_missing') }}</p>
        </div>

        <div v-if="checks.renamed.length > 0">
            <h4 class="font-medium">{{ t('applications.renamed') }}</h4>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                <li v-for="(item, index) in checks.renamed" :key="index">
                    {{ t('applications.renamed_item', item) }}
                </li>
            </ul>
        </div>

        <details v-if="checks.unsourced.length > 0">
            <summary class="cursor-pointer font-medium">
                {{ t('applications.unsourced') }} ({{
                    checks.unsourced.length
                }})
            </summary>
            <p class="mt-1 text-muted-foreground">
                {{ t('applications.unsourced_help') }}
            </p>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                <li v-for="(item, index) in checks.unsourced" :key="index">
                    {{ t(`applications.part.${item.part}`) }}: «{{ item.text }}»
                </li>
            </ul>
        </details>
    </section>
</template>
