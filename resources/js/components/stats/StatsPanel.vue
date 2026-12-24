<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import NextStepCard from '@/components/stats/NextStepCard.vue';
import StatsComparison from '@/components/stats/StatsComparison.vue';
import WeeklyChart from '@/components/stats/WeeklyChart.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import {
    medianText,
    outOf,
    percent,
    statsMeasures,
    statsPeriods,
} from '@/lib/stats';
import type { NextStep, Stats, StatsMeasure } from '@/lib/stats';
import { dashboard } from '@/routes';
import { results } from '@/routes/applications';

const props = defineProps<{
    stats: Stats;
    /** Null once something was sent. */
    nextStep: NextStep | null;
}>();

function list(measure: StatsMeasure) {
    return results({ query: { period: props.stats.period, measure } });
}
</script>

<template>
    <section
        class="mt-6 rounded-xl border p-4 text-sm"
        aria-labelledby="stats"
        data-test="stats"
    >
        <h3 id="stats" class="text-base font-medium">{{ t('stats.title') }}</h3>

        <NextStepCard v-if="nextStep" class="mt-3" :step="nextStep" />

        <template v-else>
            <p class="text-muted-foreground">{{ t('stats.description') }}</p>

            <nav
                class="mt-4 flex flex-wrap gap-2"
                :aria-label="t('stats.period')"
            >
                <Button
                    v-for="period in statsPeriods"
                    :key="period"
                    as-child
                    size="sm"
                    :variant="period === stats.period ? 'default' : 'outline'"
                >
                    <Link
                        :href="dashboard({ query: { period } })"
                        :only="['stats']"
                        preserve-scroll
                        preserve-state
                        replace
                        :aria-current="
                            period === stats.period ? 'true' : undefined
                        "
                        :data-test="`period-${period}`"
                        >{{ t(`stats.period.${period}`) }}</Link
                    >
                </Button>
            </nav>

            <p
                v-if="stats.counts.sent === 0"
                class="mt-4 text-muted-foreground"
                data-test="stats-none"
            >
                {{ t('stats.none') }}
            </p>

            <div v-else class="mt-4 space-y-6">
                <dl class="grid grid-cols-2 gap-3 md:grid-cols-3">
                    <div
                        v-for="measure in statsMeasures"
                        :key="measure"
                        class="relative flex flex-col rounded-lg border p-3 hover:bg-accent/50"
                        :data-test="`measure-${measure}`"
                    >
                        <dt class="text-muted-foreground">
                            {{ t(`stats.measure.${measure}`) }}
                        </dt>
                        <dd>
                            <Link
                                :href="list(measure)"
                                class="text-2xl font-semibold outline-none after:absolute after:inset-0 after:rounded-lg focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                >{{
                                    measure === 'sent'
                                        ? stats.counts.sent
                                        : percent(
                                              stats.counts[measure],
                                              stats.counts.sent,
                                          )
                                }}</Link
                            >
                            <p v-if="measure !== 'sent'">
                                {{
                                    outOf(
                                        stats.counts[measure],
                                        stats.counts.sent,
                                    )
                                }}
                            </p>
                            <p
                                v-if="measure === 'replied'"
                                class="text-muted-foreground"
                            >
                                {{ t('stats.replied_help') }}
                            </p>
                        </dd>
                    </div>
                    <div
                        class="relative flex flex-col rounded-lg border p-3"
                        :class="{
                            'hover:bg-accent/50': stats.median_days !== null,
                        }"
                        data-test="median"
                    >
                        <dt class="text-muted-foreground">
                            {{ t('stats.median') }}
                        </dt>
                        <dd v-if="stats.median_days === null">
                            {{
                                t('stats.median_missing', {
                                    needed: stats.median_from,
                                    count: stats.counts.replied,
                                })
                            }}
                        </dd>
                        <dd v-else>
                            <Link
                                :href="list('replied')"
                                class="text-2xl font-semibold outline-none after:absolute after:inset-0 after:rounded-lg focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                                >{{ medianText(stats.median_days) }}</Link
                            >
                            <p class="text-muted-foreground">
                                {{ t('stats.median_help') }}
                            </p>
                        </dd>
                    </div>
                </dl>

                <WeeklyChart :stats="stats" />
                <StatsComparison :stats="stats" />
            </div>
        </template>
    </section>
</template>
