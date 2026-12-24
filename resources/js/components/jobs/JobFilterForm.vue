<script setup lang="ts">
import { Search, SlidersHorizontal } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { countFilters, toFields, toQuery, workModes } from '@/lib/jobs';
import type { JobFilters, JobSource } from '@/lib/jobs';

const props = defineProps<{
    filters: JobFilters;
    sources: JobSource[];
    archived: boolean;
}>();

const emit = defineEmits<{
    search: [filters: ReturnType<typeof toQuery>];
}>();

const fields = ref(toFields(props.filters));
const active = computed(() => countFilters(props.filters));
const open = ref(active.value > 0);

// Going back, or opening a saved search, brings other filters.
watch(
    () => JSON.stringify(props.filters),
    () => {
        fields.value = toFields(props.filters);
        open.value ||= active.value > 0;
    },
);

const any = 'any';
const choice = (field: 'posted_within' | 'score' | 'applied') =>
    computed({
        get: () => fields.value[field] || any,
        set: (value) => (fields.value[field] = value === any ? '' : value),
    });
const postedWithin = choice('posted_within');
const score = choice('score');
const applied = choice('applied');

const anyOption = { value: any, label: t('jobs.filter.any') };
const dates = [
    anyOption,
    ...(['day', 'week', 'month'] as const).map((value) => ({
        value,
        label: t(`jobs.filter.posted_within.${value}`),
    })),
];
const scores = [
    anyOption,
    // One from the address may be another number.
    ...[...new Set(['40', '70', fields.value.score])]
        .filter(Boolean)
        .map((value) => ({
            value,
            label: t('jobs.filter.score_from', { score: value }),
        })),
];
const applications = [
    anyOption,
    { value: '0', label: t('jobs.filter.applied.no') },
    { value: '1', label: t('jobs.filter.applied.yes') },
];
const sourceOptions = computed(() =>
    [...new Set([...props.sources, ...fields.value.source])].map((value) => ({
        value,
        label: t(`jobs.source.${value}`),
    })),
);

function toggle<T>(list: T[], value: T, now: boolean): T[] {
    return now ? [...list, value] : list.filter((other) => other !== value);
}

function clear(): void {
    fields.value = toFields({});
    emit('search', {});
}
</script>

<template>
    <form
        class="mb-6 rounded-xl border p-4"
        role="search"
        @submit.prevent="emit('search', toQuery(fields))"
    >
        <Label for="filter-q">{{ t('jobs.filter.q') }}</Label>
        <div class="mt-2 flex flex-wrap gap-2">
            <Input
                id="filter-q"
                v-model="fields.q"
                type="search"
                maxlength="200"
                class="min-w-40 flex-1"
                aria-describedby="filter-q-help"
            />
            <Button type="submit">
                <Search />
                {{ t('jobs.filter.submit') }}
            </Button>
            <Button
                type="button"
                variant="outline"
                :aria-expanded="open"
                aria-controls="job-filters"
                data-test="more-filters"
                @click="open = !open"
            >
                <SlidersHorizontal />
                {{
                    active > 0
                        ? t('jobs.filter.more_active', { count: active })
                        : t('jobs.filter.more')
                }}
            </Button>
            <Button
                v-if="Object.keys(filters).length > 0"
                type="button"
                variant="ghost"
                @click="clear"
                >{{ t('jobs.filter.clear') }}</Button
            >
        </div>
        <p id="filter-q-help" class="mt-2 text-sm text-muted-foreground">
            {{ t('jobs.filter.q_help') }}
        </p>

        <div
            v-show="open"
            id="job-filters"
            class="mt-4 grid gap-4 border-t pt-4 sm:grid-cols-2"
        >
            <div class="grid content-start gap-2">
                <Label for="filter-exclude">{{
                    t('jobs.filter.exclude')
                }}</Label>
                <Input
                    id="filter-exclude"
                    v-model="fields.exclude"
                    maxlength="200"
                    :placeholder="t('jobs.filter.exclude_example')"
                />
            </div>
            <div class="grid content-start gap-2">
                <Label for="filter-location">{{
                    t('jobs.filter.location')
                }}</Label>
                <Input
                    id="filter-location"
                    v-model="fields.location"
                    maxlength="100"
                    :placeholder="t('jobs.filter.location_example')"
                />
            </div>
            <fieldset class="flex flex-wrap content-start gap-x-4 gap-y-2">
                <legend class="mb-2 text-sm leading-none font-medium">
                    {{ t('jobs.field.work_mode') }}
                </legend>
                <Label
                    v-for="mode in workModes"
                    :key="mode.value"
                    class="py-1 font-normal"
                >
                    <Checkbox
                        :model-value="fields.work_mode.includes(mode.value)"
                        @update:model-value="
                            fields.work_mode = toggle(
                                fields.work_mode,
                                mode.value,
                                $event === true,
                            )
                        "
                    />
                    {{ mode.label }}
                </Label>
            </fieldset>
            <fieldset class="flex flex-wrap content-start gap-x-4 gap-y-2">
                <legend class="mb-2 text-sm leading-none font-medium">
                    {{ t('jobs.field.source') }}
                </legend>
                <Label
                    v-for="source in sourceOptions"
                    :key="source.value"
                    class="py-1 font-normal"
                >
                    <Checkbox
                        :model-value="fields.source.includes(source.value)"
                        @update:model-value="
                            fields.source = toggle(
                                fields.source,
                                source.value,
                                $event === true,
                            )
                        "
                    />
                    {{ source.label }}
                </Label>
            </fieldset>
            <div class="grid content-start gap-2">
                <Label for="filter-posted">{{
                    t('jobs.filter.posted_within')
                }}</Label>
                <OptionSelect
                    id="filter-posted"
                    v-model="postedWithin"
                    :options="dates"
                />
            </div>
            <div class="grid content-start gap-2">
                <Label for="filter-applied">{{
                    t('jobs.filter.applied')
                }}</Label>
                <OptionSelect
                    id="filter-applied"
                    v-model="applied"
                    :options="applications"
                />
            </div>
            <div class="grid content-start gap-2">
                <Label for="filter-salary">{{ t('jobs.filter.salary') }}</Label>
                <Input
                    id="filter-salary"
                    v-model="fields.salary"
                    type="number"
                    min="1"
                    max="9999999"
                    step="1"
                    inputmode="numeric"
                />
                <Label v-if="fields.salary" class="py-1 font-normal">
                    <Checkbox v-model="fields.unknown_salary" />
                    {{ t('jobs.filter.unknown_salary') }}
                </Label>
            </div>
            <div class="grid content-start gap-2">
                <Label for="filter-score">{{ t('jobs.filter.score') }}</Label>
                <OptionSelect
                    id="filter-score"
                    v-model="score"
                    :options="scores"
                />
            </div>
            <Label v-if="!archived" class="py-1 font-normal sm:col-span-2">
                <Checkbox v-model="fields.closed" />
                {{ t('jobs.filter.closed') }}
            </Label>
        </div>
    </form>
</template>
