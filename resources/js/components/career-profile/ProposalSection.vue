<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FactBody from '@/components/career-profile/FactBody.vue';
import ProposalItem from '@/components/career-profile/ProposalItem.vue';
import { Button } from '@/components/ui/button';
import type { CareerFact, CareerFactKind } from '@/lib/careerFacts';
import { experienceName, groupProposals, inSection } from '@/lib/careerImport';
import type { Proposal } from '@/lib/careerImport';
import { t } from '@/lib/i18n';
import { acceptSection } from '@/routes/career-imports';

const props = defineProps<{
    importId: number;
    kind: CareerFactKind;
    /** Every proposal and every fact, in order. */
    proposals: Proposal[];
    facts: CareerFact[];
}>();

const processing = ref(false);

const title = computed(() => t(`career_profile.section.${props.kind}`));
const own = computed(() => inSection(props.proposals, props.kind));
const groups = computed(() => groupProposals(own.value, props.facts));
const current = computed(() =>
    props.facts.filter((fact) => fact.kind === props.kind),
);

function childrenOf<T extends { parent_id: string | null }>(
    list: T[],
    id: string,
): T[] {
    return list.filter((item) => item.parent_id === id);
}

function acceptAll(): void {
    router.post(
        acceptSection(props.importId).url,
        { kind: props.kind },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <section
        v-if="own.length > 0"
        class="mt-8 border-t pt-6"
        :aria-labelledby="`${kind}-title`"
        :data-test="`section-${kind}`"
    >
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <h3 :id="`${kind}-title`" class="font-medium">{{ title }}</h3>
            <Button
                size="sm"
                variant="outline"
                :disabled="processing"
                :aria-label="
                    t('career_import.accept_section_named', { name: title })
                "
                @click="acceptAll"
                >{{ t('career_import.accept_section') }}</Button
            >
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            <div class="min-w-0">
                <h4 class="text-sm text-muted-foreground">
                    {{ t('career_import.from_cv') }}
                </h4>
                <template
                    v-for="group in groups"
                    :key="group.parent?.id ?? 'rest'"
                >
                    <p
                        v-if="group.parent"
                        class="mt-3 text-sm font-medium wrap-anywhere"
                    >
                        {{
                            t('career_import.results_of', {
                                name: experienceName(group.parent),
                            })
                        }}
                    </p>
                    <ul class="divide-y">
                        <li v-for="item in group.proposals" :key="item.id">
                            <ProposalItem
                                :proposal="item"
                                :achievements="childrenOf(own, item.id)"
                            />
                        </li>
                    </ul>
                </template>
            </div>

            <div class="min-w-0" data-test="profile-side">
                <h4 class="text-sm text-muted-foreground">
                    {{ t('career_import.in_profile') }}
                </h4>
                <p
                    v-if="current.length === 0"
                    class="py-3 text-sm text-muted-foreground"
                >
                    {{ t(`career_profile.empty.${kind}`) }}
                </p>
                <ul v-else class="divide-y">
                    <li
                        v-for="fact in current"
                        :key="fact.id"
                        class="space-y-1 py-3 wrap-anywhere"
                    >
                        <FactBody :fact="fact" />
                        <ul
                            v-if="childrenOf(facts, fact.id).length > 0"
                            class="mt-2 space-y-2 border-l pl-4"
                        >
                            <li
                                v-for="child in childrenOf(facts, fact.id)"
                                :key="child.id"
                            >
                                <FactBody :fact="child" />
                            </li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>
