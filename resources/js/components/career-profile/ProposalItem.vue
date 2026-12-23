<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check, Pencil, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import FactBody from '@/components/career-profile/FactBody.vue';
import FactDialog from '@/components/career-profile/FactDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { factTitle } from '@/lib/careerFacts';
import { problemLabels } from '@/lib/careerImport';
import type { Proposal } from '@/lib/careerImport';
import { t } from '@/lib/i18n';
import { accept, destroy, update } from '@/routes/career-proposals';

const props = defineProps<{
    proposal: Proposal;
    /** Achievements that wait for the decision about this experience. */
    achievements?: Proposal[];
}>();

const editing = ref(false);
const processing = ref(false);

const single = computed(() =>
    ['contact', 'summary', 'preferences'].includes(props.proposal.kind),
);
const name = computed(() =>
    single.value
        ? t(`career_profile.item.${props.proposal.kind}`)
        : factTitle(props.proposal),
);
const waits = computed(() => props.proposal.parent_id !== null);
const differs = computed(
    () => props.proposal.current !== null && !props.proposal.same,
);
const blocked = computed(
    () => processing.value || props.proposal.problems.length > 0,
);

const options = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};

function choose(choice?: 'replace' | 'add'): void {
    router.post(
        accept(props.proposal.id).url,
        choice ? { choice } : {},
        options,
    );
}

function refuse(): void {
    router.delete(destroy(props.proposal.id).url, options);
}
</script>

<template>
    <div class="space-y-3 py-3" data-test="proposal">
        <div class="space-y-1 wrap-anywhere">
            <FactBody :fact="proposal" />
        </div>

        <div
            v-if="!proposal.quote || proposal.same || proposal.edited"
            class="flex flex-wrap gap-2"
        >
            <Badge
                v-if="!proposal.quote"
                variant="destructive"
                class="whitespace-normal"
                >{{ t('career_import.no_quote') }}</Badge
            >
            <Badge v-if="proposal.same" variant="secondary">{{
                t('career_import.already_there')
            }}</Badge>
            <Badge v-if="proposal.edited" variant="outline">{{
                t('career_import.changed')
            }}</Badge>
        </div>

        <details v-if="proposal.quote" class="text-sm">
            <summary class="cursor-pointer text-muted-foreground">
                {{ t('career_import.quote') }}
            </summary>
            <blockquote
                class="mt-2 border-l-2 pl-3 wrap-anywhere whitespace-pre-line"
            >
                {{ proposal.quote }}
            </blockquote>
        </details>

        <div
            v-if="differs && proposal.current"
            class="space-y-1 rounded-md bg-muted p-3 wrap-anywhere"
            data-test="current"
        >
            <p class="text-xs text-muted-foreground">
                {{ t('career_import.different') }}
            </p>
            <FactBody :fact="proposal.current" />
        </div>

        <p v-if="proposal.problems.length > 0" class="text-sm font-medium">
            {{
                t('career_import.problems', { fields: problemLabels(proposal) })
            }}
        </p>
        <p v-if="waits" class="text-sm text-muted-foreground">
            {{ t('career_import.waits') }}
        </p>

        <div class="flex flex-wrap gap-2">
            <template v-if="!waits">
                <Button
                    v-if="proposal.same"
                    size="sm"
                    variant="outline"
                    :disabled="processing"
                    :aria-label="t('career_import.dismiss_named', { name })"
                    @click="choose()"
                >
                    <Check />
                    {{ t('career_import.dismiss') }}
                </Button>
                <template v-else-if="differs">
                    <Button
                        size="sm"
                        :disabled="blocked"
                        :aria-label="t('career_import.replace_named', { name })"
                        @click="choose('replace')"
                    >
                        <Check />
                        {{ t('career_import.replace') }}
                    </Button>
                    <Button
                        v-if="!single"
                        size="sm"
                        variant="outline"
                        :disabled="blocked"
                        :aria-label="
                            t('career_import.add_apart_named', { name })
                        "
                        @click="choose('add')"
                        >{{ t('career_import.add_apart') }}</Button
                    >
                </template>
                <Button
                    v-else
                    size="sm"
                    :disabled="blocked"
                    :aria-label="t('career_import.accept_named', { name })"
                    @click="choose()"
                >
                    <Check />
                    {{ t('career_import.accept') }}
                </Button>
            </template>
            <template v-if="!proposal.same">
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="processing"
                    :aria-label="t('career_import.edit_named', { name })"
                    @click="editing = true"
                >
                    <Pencil />
                    {{ t('career_import.edit') }}
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    :disabled="processing"
                    :aria-label="
                        differs
                            ? t('career_import.keep_current_named', { name })
                            : t('career_import.refuse_named', { name })
                    "
                    @click="refuse"
                >
                    <X />
                    {{
                        differs
                            ? t('career_import.keep_current')
                            : t('career_import.refuse')
                    }}
                </Button>
            </template>
        </div>

        <template v-if="achievements && achievements.length > 0">
            <p
                v-if="proposal.current === null"
                class="text-xs text-muted-foreground"
            >
                {{ t('career_import.refuse_all') }}
            </p>
            <ul class="divide-y border-l pl-4">
                <li v-for="item in achievements" :key="item.id">
                    <ProposalItem :proposal="item" />
                </li>
            </ul>
        </template>

        <FactDialog
            v-model:open="editing"
            :kind="proposal.kind"
            :fact="proposal"
            :update-url="update(proposal.id).url"
        />
    </div>
</template>
