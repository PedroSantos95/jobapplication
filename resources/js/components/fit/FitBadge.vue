<script setup lang="ts">
import { CircleCheck, CircleHelp, CircleX } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { scoreLabel } from '@/lib/fit';
import type { FitSummary } from '@/lib/fit';
import { t } from '@/lib/i18n';

defineProps<{ fit: FitSummary }>();

const icons = { apply: CircleCheck, maybe: CircleHelp, skip: CircleX };
const colors = {
    apply: 'border-green-600/50 text-green-800 dark:text-green-300',
    maybe: 'border-amber-600/50 text-amber-800 dark:text-amber-300',
    skip: 'border-red-600/50 text-red-800 dark:text-red-300',
};
</script>

<template>
    <span class="flex flex-wrap items-center gap-2" data-test="fit">
        <Badge
            variant="outline"
            :class="fit.outdated ? '' : colors[fit.recommendation]"
        >
            <component :is="icons[fit.recommendation]" />
            {{ scoreLabel(fit) }} ·
            {{ t(`jobs.fit.recommendation.${fit.recommendation}`) }}
        </Badge>
        <Badge v-if="fit.outdated" variant="secondary" data-test="outdated">{{
            t('jobs.fit.outdated')
        }}</Badge>
    </span>
</template>
