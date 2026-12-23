<script setup lang="ts">
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import FactDialog from '@/components/career-profile/FactDialog.vue';
import FactItem from '@/components/career-profile/FactItem.vue';
import { Button } from '@/components/ui/button';
import type { CareerFact, CareerFactKind } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

const props = defineProps<{
    kind: CareerFactKind;
    /** Every fact of the profile, in order. */
    facts: CareerFact[];
    parentId?: string;
}>();

const adding = ref(false);

const own = computed(() =>
    props.facts.filter(
        (fact) =>
            fact.kind === props.kind &&
            fact.parent_id === (props.parentId ?? null),
    ),
);
const canAdd = computed(
    () =>
        own.value.length === 0 ||
        !['contact', 'summary', 'preferences'].includes(props.kind),
);
</script>

<template>
    <div class="space-y-3">
        <p v-if="own.length === 0" class="text-sm text-muted-foreground">
            {{ t(`career_profile.empty.${kind}`) }}
        </p>
        <ul v-else class="divide-y">
            <li
                v-for="(fact, index) in own"
                :key="fact.id"
                class="py-1 first:pt-0 last:pb-0"
            >
                <FactItem
                    :fact="fact"
                    :first="index === 0"
                    :last="index === own.length - 1"
                >
                    <FactList
                        v-if="kind === 'experience'"
                        class="mt-1 mb-3 border-l pl-4"
                        kind="achievement"
                        :facts="facts"
                        :parent-id="fact.id"
                    />
                </FactItem>
            </li>
        </ul>

        <Button
            v-if="canAdd"
            size="sm"
            variant="outline"
            @click="adding = true"
        >
            <Plus />
            {{ t(`career_profile.add.${kind}`) }}
        </Button>

        <FactDialog v-model:open="adding" :kind="kind" :parent-id="parentId" />
    </div>
</template>
