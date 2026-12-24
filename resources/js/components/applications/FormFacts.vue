<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import CopyButton from '@/components/CopyButton.vue';
import { factRows } from '@/lib/kit';
import type { FormFacts } from '@/lib/kit';
import { t } from '@/lib/i18n';
import { show as profile } from '@/routes/career-profile';

const props = defineProps<{ facts: FormFacts }>();
const rows = computed(() => factRows(props.facts));
</script>

<template>
    <section
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="kit-facts"
        data-test="facts"
    >
        <h3 id="kit-facts" class="mb-2 text-base font-medium">
            {{ t('kit.facts') }}
        </h3>
        <p class="mb-2 text-muted-foreground">
            {{ t('kit.facts_help') }}
            <Link
                :href="profile()"
                class="font-medium text-foreground underline underline-offset-4"
                >{{ t('kit.open_profile') }}</Link
            >
        </p>
        <dl class="divide-y">
            <div
                v-for="(row, index) in rows"
                :key="index"
                class="flex items-center justify-between gap-4 py-3"
                data-test="fact"
            >
                <div class="min-w-0">
                    <dt class="text-muted-foreground">{{ row.label }}</dt>
                    <dd
                        :class="
                            row.value === null
                                ? 'text-muted-foreground italic'
                                : 'font-medium'
                        "
                    >
                        {{ row.value ?? t('kit.not_in_profile') }}
                    </dd>
                </div>
                <dd v-if="row.value !== null" class="shrink-0">
                    <CopyButton :text="row.value" :name="row.label" />
                </dd>
            </div>
        </dl>
    </section>
</template>
