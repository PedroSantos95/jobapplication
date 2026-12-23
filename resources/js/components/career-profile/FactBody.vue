<script setup lang="ts">
import { computed } from 'vue';
import {
    englishName,
    factDetails,
    factRows,
    factTitle,
} from '@/lib/careerFacts';
import type { CareerFact } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

/** What a fact says, without anything to change it. */
const props = defineProps<{ fact: Pick<CareerFact, 'kind' | 'data'> }>();

const asRows = computed(() =>
    ['contact', 'preferences'].includes(props.fact.kind),
);
const asText = computed(() =>
    ['summary', 'achievement'].includes(props.fact.kind),
);
// What a CV proposes is untrusted, so no other scheme becomes a link.
const link = computed(() => {
    const url = String(props.fact.data.url ?? '');

    return /^https?:\/\//i.test(url) ? url : '';
});
const details = computed(() => factDetails(props.fact));
</script>

<template>
    <dl v-if="asRows" class="grid gap-3 sm:grid-cols-2">
        <div v-for="row in factRows(fact)" :key="row.label">
            <dt class="text-xs text-muted-foreground">
                {{ row.label }}
            </dt>
            <dd class="text-sm">{{ row.value }}</dd>
        </div>
        <p
            v-if="factRows(fact).length === 0"
            class="text-sm text-muted-foreground"
        >
            {{ t(`career_profile.empty.${fact.kind}`) }}
        </p>
    </dl>
    <p v-else-if="asText" class="text-sm whitespace-pre-line">
        {{ fact.data.text }}
    </p>
    <template v-else>
        <p class="text-sm font-medium">{{ factTitle(fact) }}</p>
        <p v-if="englishName(fact)" class="text-sm text-muted-foreground">
            {{ t('career_profile.in_english', { name: englishName(fact) }) }}
        </p>
        <p v-if="details" class="text-sm text-muted-foreground">
            {{ details }}
        </p>
        <p v-if="fact.data.description" class="text-sm whitespace-pre-line">
            {{ fact.data.description }}
        </p>
        <a
            v-if="link"
            :href="link"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-block text-sm underline underline-offset-4"
            >{{ link }}</a
        >
    </template>
</template>
