<script setup lang="ts">
import { computed } from 'vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { Option } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

defineProps<{
    options: Option[];
    /** Offer a choice that clears the value. */
    clearable?: boolean;
    placeholder?: string;
}>();

const model = defineModel<string>({ required: true });

defineOptions({ inheritAttrs: false });

// A select item cannot have an empty value.
const cleared = 'none';
const selected = computed({
    get: () => model.value,
    set: (value) => {
        model.value = value === cleared ? '' : value;
    },
});
</script>

<template>
    <Select v-model="selected">
        <SelectTrigger class="w-full" v-bind="$attrs">
            <SelectValue
                :placeholder="placeholder ?? t('career_profile.not_set')"
            />
        </SelectTrigger>
        <SelectContent>
            <SelectItem v-if="clearable" :value="cleared">{{
                t('career_profile.not_set')
            }}</SelectItem>
            <SelectItem
                v-for="option in options"
                :key="option.value"
                :value="option.value"
                >{{ option.label }}</SelectItem
            >
        </SelectContent>
    </Select>
</template>
