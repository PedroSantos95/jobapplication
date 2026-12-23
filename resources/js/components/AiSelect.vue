<script setup lang="ts">
import { computed } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Label } from '@/components/ui/label';
import { aiNotice, aiOptions } from '@/lib/ai';
import type { AiChoice, AiName } from '@/lib/ai';
import { t } from '@/lib/i18n';

const props = defineProps<{
    id: string;
    ai: AiChoice;
    label?: string;
    help?: string;
    /** Offer every AI, also what no computer has. */
    all?: boolean;
}>();

const model = defineModel<AiName>({ required: true });

const options = computed(() => aiOptions(props.ai, props.all));
const notice = computed(() => aiNotice(model.value, props.ai.statuses));
// The shared select only knows texts.
const selected = computed({
    get: (): string => model.value,
    set: (value) => (model.value = value as AiName),
});
</script>

<template>
    <!-- With a single AI there is nothing to choose. -->
    <div v-if="options.length > 1 || notice" class="grid gap-2">
        <template v-if="options.length > 1">
            <Label :for="id">{{ label ?? t('ai.field') }}</Label>
            <OptionSelect
                :id="id"
                v-model="selected"
                :options="options"
                :aria-describedby="`${id}-help`"
            />
        </template>
        <div :id="`${id}-help`" class="space-y-1 text-sm" aria-live="polite">
            <p v-if="notice" data-test="ai-notice">{{ notice }}</p>
            <p v-if="help" class="text-muted-foreground">{{ help }}</p>
        </div>
    </div>
</template>
