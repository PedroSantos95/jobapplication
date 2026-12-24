<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { House } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import DaysDialog from '@/components/follow-ups/DaysDialog.vue';
import FollowUpList from '@/components/follow-ups/FollowUpList.vue';
import Heading from '@/components/Heading.vue';
import NextStepCard from '@/components/stats/NextStepCard.vue';
import StatsPanel from '@/components/stats/StatsPanel.vue';
import { formatDay, today } from '@/lib/dates';
import type { FollowUp } from '@/lib/followUps';
import { t } from '@/lib/i18n';
import type { NextStep, Stats } from '@/lib/stats';
import { dashboard } from '@/routes';

defineProps<{
    has_applications: boolean;
    follow_ups: FollowUp[];
    /** Days without an answer before a reminder. */
    follow_up_days: number;
    /** Null once something was sent. */
    next_step: NextStep | null;
    stats: Stats;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.home'), href: dashboard() }],
    },
});
</script>

<template>
    <Head :title="t('nav.home')" />

    <EmptyPage
        v-if="!has_applications"
        :title="t('nav.home')"
        :description="formatDay(today())"
        :icon="House"
    >
        <NextStepCard v-if="next_step" :step="next_step" />
    </EmptyPage>

    <div v-else class="w-full max-w-6xl px-4 py-6">
        <Heading :title="t('nav.home')" :description="formatDay(today())" />

        <FollowUpList
            :title="t('follow_ups.title')"
            :items="follow_ups"
            :empty="t('follow_ups.empty')"
        >
            <template #description>
                <p class="text-muted-foreground">
                    {{
                        t(
                            follow_up_days === 1
                                ? 'follow_ups.after_one'
                                : 'follow_ups.after',
                            { days: follow_up_days },
                        )
                    }}
                </p>
            </template>
            <template #actions>
                <DaysDialog :days="follow_up_days" />
            </template>
        </FollowUpList>

        <StatsPanel :stats="stats" :next-step="next_step" />
    </div>
</template>
