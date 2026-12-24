<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { formatDay } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { chartTicks, hasWeekLabel } from '@/lib/stats';
import type { Stats } from '@/lib/stats';
import { results } from '@/routes/applications';

const props = defineProps<{ stats: Stats }>();

const series = [
    { key: 'sent', color: 'bg-stats-sent' },
    { key: 'replied', color: 'bg-stats-replied' },
] as const;

const weeks = computed(() => props.stats.weeks);
const ticks = computed(() => chartTicks(weeks.value));
const active = ref<number>();
const plot = ref<HTMLElement>();

const label = computed(() =>
    t('stats.chart_label', {
        from: formatDay(weeks.value[0].start),
        to: formatDay(weeks.value[weeks.value.length - 1].start),
        sent: props.stats.counts.sent,
        replied: props.stats.counts.replied,
    }),
);

const hint = computed(() => {
    const week =
        active.value === undefined ? undefined : weeks.value[active.value];

    return week
        ? t('stats.week_values', {
              day: formatDay(week.start),
              sent: week.sent,
              replied: week.replied,
          })
        : t('stats.chart_hint');
});

// With many weeks the chart scrolls, and the newest come first.
watch(
    () => props.stats.period,
    () => {
        active.value = undefined;
        void nextTick(() =>
            plot.value?.scrollTo({ left: plot.value.scrollWidth }),
        );
    },
    { immediate: true },
);
</script>

<template>
    <!-- The scheme is for the bars that scroll. -->
    <div class="scheme-light dark:scheme-dark">
        <h4 id="stats-chart" class="font-medium">{{ t('stats.chart') }}</h4>
        <p class="text-muted-foreground">{{ t('stats.chart_help') }}</p>

        <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1" aria-hidden="true">
            <li
                v-for="{ key, color } in series"
                :key="key"
                class="flex items-center gap-2"
            >
                <span
                    class="size-3 rounded-sm forced-color-adjust-none"
                    :class="color"
                />
                {{ t(`stats.measure.${key}`) }}
            </li>
        </ul>
        <p
            class="mt-2 min-h-10 text-muted-foreground sm:min-h-5"
            aria-hidden="true"
            data-test="chart-values"
        >
            {{ hint }}
        </p>

        <div
            class="mt-2 flex gap-2"
            role="img"
            :aria-label="label"
            data-test="chart"
        >
            <div
                class="flex h-40 flex-col justify-between text-right text-xs leading-none text-muted-foreground tabular-nums"
            >
                <span v-for="tick in ticks" :key="tick" class="-my-1.5">{{
                    tick
                }}</span>
            </div>
            <!-- The padding keeps the first and last days inside. -->
            <div ref="plot" class="-mt-2 min-w-0 flex-1 overflow-x-auto pt-2">
                <div class="relative w-max min-w-full px-3">
                    <div
                        class="absolute inset-x-0 top-0 flex h-40 flex-col justify-between"
                    >
                        <span
                            v-for="tick in ticks"
                            :key="tick"
                            class="h-px bg-border"
                        />
                    </div>
                    <div class="relative flex" @mouseleave="active = undefined">
                        <div
                            v-for="(week, index) in weeks"
                            :key="week.start"
                            class="min-w-5 flex-1"
                            data-test="chart-week"
                            @mouseenter="active = index"
                            @click="active = index"
                        >
                            <div
                                class="flex h-40 items-end justify-center gap-0.5 px-0.5"
                                :class="{ 'bg-muted': active === index }"
                            >
                                <span
                                    v-for="{ key, color } in series"
                                    :key="key"
                                    class="max-w-6 flex-1 rounded-t forced-color-adjust-none"
                                    :class="color"
                                    :style="{
                                        height: `${(100 * week[key]) / ticks[0]}%`,
                                    }"
                                />
                            </div>
                            <div class="relative h-6 text-xs">
                                <span
                                    v-if="hasWeekLabel(index, weeks.length)"
                                    class="absolute top-1.5 left-1/2 -translate-x-1/2 text-muted-foreground tabular-nums"
                                    >{{
                                        formatDay(week.start).slice(0, 5)
                                    }}</span
                                >
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <details class="mt-3">
            <summary
                class="w-fit cursor-pointer underline-offset-4 hover:underline"
            >
                {{ t('stats.chart_table') }}
            </summary>
            <div class="mt-2 max-h-80 max-w-md overflow-y-auto">
                <table class="w-full" aria-labelledby="stats-chart">
                    <thead>
                        <tr class="border-b text-left">
                            <th scope="col" class="py-1.5 pr-2 font-medium">
                                {{ t('stats.week', { day: '' }).trim() }}
                            </th>
                            <th
                                v-for="{ key } in series"
                                :key="key"
                                scope="col"
                                class="py-1.5 pr-2 text-right font-medium"
                            >
                                {{ t(`stats.measure.${key}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="week in weeks"
                            :key="week.start"
                            class="border-b last:border-0"
                        >
                            <th
                                scope="row"
                                class="py-1.5 pr-2 text-left font-normal"
                            >
                                {{ formatDay(week.start) }}
                            </th>
                            <td
                                v-for="{ key } in series"
                                :key="key"
                                class="py-1.5 pr-2 text-right tabular-nums"
                            >
                                <Link
                                    v-if="week[key] > 0"
                                    :href="
                                        results({
                                            query: {
                                                period: stats.period,
                                                measure: key,
                                                week: week.start,
                                            },
                                        })
                                    "
                                    class="underline underline-offset-4"
                                    :aria-label="
                                        t('stats.open', {
                                            what: `${t(`stats.measure.${key}`)}, ${t('stats.week', { day: formatDay(week.start) })}, ${week[key]}`,
                                        })
                                    "
                                    >{{ week[key] }}</Link
                                >
                                <template v-else>0</template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </div>
</template>
