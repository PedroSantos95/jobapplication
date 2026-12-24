<script setup lang="ts">
import { Link, useRemember } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import type { Ref } from 'vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import {
    groupLabel,
    outOf,
    percent,
    statsDimensions,
    statsMeasures,
} from '@/lib/stats';
import type { Stats, StatsDimension } from '@/lib/stats';
import { results } from '@/routes/applications';

const props = defineProps<{ stats: Stats }>();

const by = useRemember(
    ref<StatsDimension>('source'),
    'stats-compare',
) as Ref<StatsDimension>;
const options = statsDimensions.map((value) => ({
    value,
    label: t(`stats.by.${value}`),
}));
const early = computed(
    () => props.stats.counts.sent < props.stats.compare_from,
);
</script>

<template>
    <div data-test="comparison">
        <h4 class="font-medium">{{ t('stats.compare') }}</h4>
        <p v-if="early" class="text-muted-foreground" data-test="too-early">
            {{
                t('stats.too_early', {
                    needed: stats.compare_from,
                    count: stats.counts.sent,
                })
            }}
        </p>
        <template v-else>
            <p class="text-muted-foreground">
                {{ t('stats.compare_help', { needed: stats.compare_from }) }}
            </p>
            <div class="mt-3 grid gap-2 sm:max-w-xs">
                <Label for="stats-by">{{ t('stats.compare_by') }}</Label>
                <OptionSelect id="stats-by" v-model="by" :options="options" />
            </div>
            <ul class="mt-2 divide-y">
                <li
                    v-for="group in stats.groups[by]"
                    :key="group.key"
                    class="py-3"
                    :data-test="`group-${group.key}`"
                >
                    <p class="font-medium">
                        {{ groupLabel(by, group.key) }}
                        <span
                            v-if="group.counts.sent < stats.compare_from"
                            class="font-normal text-muted-foreground"
                            >· {{ t('stats.group_early') }}</span
                        >
                    </p>
                    <dl class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-5">
                        <div v-for="measure in statsMeasures" :key="measure">
                            <dt class="text-muted-foreground">
                                {{ t(`stats.measure.${measure}`) }}
                            </dt>
                            <dd class="tabular-nums">
                                <Link
                                    :href="
                                        results({
                                            query: {
                                                period: stats.period,
                                                measure,
                                                by,
                                                group: group.key,
                                            },
                                        })
                                    "
                                    class="underline underline-offset-4"
                                    >{{
                                        measure === 'sent'
                                            ? group.counts.sent
                                            : outOf(
                                                  group.counts[measure],
                                                  group.counts.sent,
                                              )
                                    }}</Link
                                >
                                <template
                                    v-if="
                                        measure !== 'sent' &&
                                        group.counts.sent >= stats.compare_from
                                    "
                                >
                                    ·
                                    {{
                                        percent(
                                            group.counts[measure],
                                            group.counts.sent,
                                        )
                                    }}</template
                                >
                            </dd>
                        </div>
                    </dl>
                </li>
            </ul>
        </template>
    </div>
</template>
