<script setup lang="ts">
import { computed } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Input } from '@/components/ui/input';
import type { Option } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

/**
 * A month as `2027-01`. Half a month, such as `2027-`, is kept as it is so
 * the server refuses it instead of losing what was typed.
 */
const model = defineModel<string>({ required: true });

defineProps<{
    id: string;
    label: string;
    invalid?: boolean;
    describedby?: string;
    clearable?: boolean;
}>();

const monthNames = new Intl.DateTimeFormat('pt-PT', {
    month: 'long',
    timeZone: 'UTC',
});
const months: Option[] = Array.from({ length: 12 }, (_, index) => ({
    value: String(index + 1).padStart(2, '0'),
    label: monthNames.format(new Date(Date.UTC(2027, index, 1))),
}));

function join(year: string, month: string): void {
    model.value = year === '' && month === '' ? '' : `${year}-${month}`;
}

const year = computed({
    get: () => model.value.split('-')[0] ?? '',
    set: (value: string | number) =>
        join(String(value).replaceAll('-', '').trim(), month.value),
});
const month = computed({
    get: () => model.value.split('-')[1] ?? '',
    set: (value: string) => join(year.value, value),
});
</script>

<template>
    <div class="grid grid-cols-[1fr_6rem] gap-2">
        <OptionSelect
            :id="id"
            v-model="month"
            :options="months"
            :clearable="clearable"
            :placeholder="t('career_profile.month')"
            :aria-label="`${label}: ${t('career_profile.month')}`"
            :aria-invalid="invalid"
            :aria-describedby="describedby"
        />
        <Input
            :id="`${id}-year`"
            v-model="year"
            inputmode="numeric"
            maxlength="4"
            :placeholder="t('career_profile.year')"
            :aria-label="`${label}: ${t('career_profile.year')}`"
            :aria-invalid="invalid"
            :aria-describedby="describedby"
        />
    </div>
</template>
