<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CirclePause } from '@lucide/vue';
import { computed } from 'vue';
import { t } from '@/lib/i18n';
import { show } from '@/routes/linkedin';

const page = usePage();

// The LinkedIn page itself says more.
const visible = computed(
    () => page.props.linkedInPaused && page.component !== 'linkedin/Show',
);
</script>

<template>
    <div
        v-if="visible"
        role="status"
        class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b bg-muted px-4 py-2 text-sm"
        data-test="linkedin-paused"
    >
        <CirclePause class="size-4 shrink-0" />
        <span>{{ t('linkedin.paused_title') }}</span>
        <Link :href="show()" class="font-medium underline underline-offset-4">{{
            t('linkedin.paused_open')
        }}</Link>
    </div>
</template>
