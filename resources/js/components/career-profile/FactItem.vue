<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    Check,
    EllipsisVertical,
    Pencil,
    Trash2,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    confirm,
    destroy,
    move,
} from '@/actions/App/Http/Controllers/CareerFactController';
import FactDialog from '@/components/career-profile/FactDialog.vue';
import { Badge } from '@/components/ui/badge';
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
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { factDetails, factRows, factTitle } from '@/lib/careerFacts';
import type { CareerFact } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

const props = defineProps<{
    fact: CareerFact;
    first: boolean;
    last: boolean;
}>();

const editing = ref(false);
const removing = ref(false);
const processing = ref(false);

const single = computed(() =>
    ['contact', 'summary', 'preferences'].includes(props.fact.kind),
);
const asRows = computed(() =>
    ['contact', 'preferences'].includes(props.fact.kind),
);
const asText = computed(() =>
    ['summary', 'achievement'].includes(props.fact.kind),
);
const title = computed(() =>
    single.value
        ? t(`career_profile.item.${props.fact.kind}`)
        : factTitle(props.fact),
);
const details = computed(() => factDetails(props.fact));

const options = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};

function moveTo(direction: 'up' | 'down'): void {
    router.patch(move(props.fact.id).url, { direction }, options);
}
</script>

<template>
    <div data-test="career-fact">
        <div class="flex items-start gap-2">
            <div class="min-w-0 flex-1 space-y-1 py-1.5 wrap-anywhere">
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
                    <p class="text-sm font-medium">{{ title }}</p>
                    <p v-if="details" class="text-sm text-muted-foreground">
                        {{ details }}
                    </p>
                    <p
                        v-if="fact.data.description"
                        class="text-sm whitespace-pre-line"
                    >
                        {{ fact.data.description }}
                    </p>
                    <a
                        v-if="fact.data.url"
                        :href="String(fact.data.url)"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-block text-sm underline underline-offset-4"
                        >{{ fact.data.url }}</a
                    >
                </template>

                <div
                    v-if="!fact.confirmed"
                    class="flex flex-wrap items-center gap-2 pt-1"
                >
                    <Badge variant="outline">{{
                        t('career_profile.unconfirmed')
                    }}</Badge>
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="processing"
                        :aria-label="
                            t('career_profile.confirm_named', { name: title })
                        "
                        @click="router.patch(confirm(fact.id).url, {}, options)"
                    >
                        <Check />
                        {{ t('career_profile.confirm') }}
                    </Button>
                </div>
            </div>

            <Button
                size="icon-sm"
                variant="ghost"
                :aria-label="t('career_profile.edit_named', { name: title })"
                @click="editing = true"
            >
                <Pencil />
            </Button>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        size="icon-sm"
                        variant="ghost"
                        :disabled="processing"
                        :aria-label="
                            t('career_profile.actions_named', { name: title })
                        "
                    >
                        <EllipsisVertical />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <template v-if="!single">
                        <DropdownMenuItem
                            :disabled="first"
                            @select="moveTo('up')"
                        >
                            <ArrowUp />
                            {{ t('career_profile.move_up') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="last"
                            @select="moveTo('down')"
                        >
                            <ArrowDown />
                            {{ t('career_profile.move_down') }}
                        </DropdownMenuItem>
                    </template>
                    <DropdownMenuItem
                        variant="destructive"
                        @select="removing = true"
                    >
                        <Trash2 />
                        {{ t('career_profile.remove') }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>

        <slot />

        <FactDialog v-model:open="editing" :kind="fact.kind" :fact="fact" />

        <Dialog v-model:open="removing">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        t('career_profile.remove_title')
                    }}</DialogTitle>
                    <DialogDescription class="wrap-anywhere">{{
                        t(
                            fact.kind === 'experience'
                                ? 'career_profile.remove_experience_text'
                                : 'career_profile.remove_text',
                            { name: title },
                        )
                    }}</DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">{{
                            t('common.cancel')
                        }}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        :disabled="processing"
                        @click="router.delete(destroy(fact.id).url, options)"
                        >{{ t('career_profile.remove') }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
