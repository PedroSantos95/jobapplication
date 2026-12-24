<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import type { NextStep } from '@/lib/stats';
import { index as applications } from '@/routes/applications';
import { show as profile } from '@/routes/career-profile';
import { index as helpers } from '@/routes/helpers';
import { index as jobs } from '@/routes/jobs';

const props = defineProps<{ step: NextStep }>();

const href = computed(
    () =>
        ({
            profile: profile(),
            helper: helpers(),
            job: jobs(),
            apply: jobs(),
            open: applications(),
            review: applications(),
            send: applications(),
        })[props.step],
);
</script>

<template>
    <div data-test="next-step">
        <p class="font-medium">{{ t(`home.next.${step}.title`) }}</p>
        <p class="mt-1 text-sm text-muted-foreground">
            {{ t(`home.next.${step}.description`) }}
        </p>
        <Button as-child class="mt-4">
            <Link :href="href">{{ t(`home.next.${step}.action`) }}</Link>
        </Button>
    </div>
</template>
