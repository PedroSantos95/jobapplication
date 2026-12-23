<script setup lang="ts">
import { CircleHelp, Equal, PencilLine, Scissors } from '@lucide/vue';
import { computed } from 'vue';
import { factText, lineMark } from '@/lib/applications';
import type { DraftFact, SourcedText } from '@/lib/applications';
import { t } from '@/lib/i18n';

const props = defineProps<{
    line: SourcedText;
    facts: Record<string, DraftFact>;
    /** Whether the facts show. The person can also open one line. */
    open: boolean;
}>();

const icons = {
    same: Equal,
    shortened: Scissors,
    reworded: PencilLine,
    unsourced: CircleHelp,
};

const mark = computed(() => lineMark(props.line, props.facts));
const sources = computed(() =>
    props.line.fact_ids.flatMap((id) => {
        const fact = props.facts[id];

        return fact === undefined ? [] : [{ id, ...fact }];
    }),
);
</script>

<template>
    <div data-test="sourced-line">
        <p>{{ line.text }}</p>
        <p
            v-if="mark === 'unsourced'"
            class="flex items-center gap-1 text-xs font-medium"
        >
            <component :is="icons[mark]" class="size-3" aria-hidden="true" />
            {{ t(`applications.mark.${mark}`) }}
        </p>
        <details v-else :open="open" class="text-xs text-muted-foreground">
            <summary class="cursor-pointer py-0.5">
                <component
                    :is="icons[mark]"
                    class="inline size-3"
                    aria-hidden="true"
                />
                {{ t(`applications.mark.${mark}`) }}
                <span class="sr-only">, {{ t('applications.mark_help') }}</span>
            </summary>
            <ul class="my-1 space-y-1 border-l-2 pl-3">
                <li v-for="fact in sources" :key="fact.id">
                    <span class="font-medium"
                        >{{ t(`career_profile.item.${fact.kind}`) }}:</span
                    >
                    {{ factText(fact) }}
                </li>
            </ul>
        </details>
    </div>
</template>
