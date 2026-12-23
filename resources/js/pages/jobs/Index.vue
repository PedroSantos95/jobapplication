<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Briefcase } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import { t } from '@/lib/i18n';
import { index } from '@/routes/jobs';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.jobs'), href: index() }],
    },
});
</script>

<template>
    <Head :title="t('nav.jobs')" />

    <EmptyPage
        :title="t('nav.jobs')"
        :empty-title="t('jobs.empty_title')"
        :empty-description="t('jobs.empty_description')"
        :icon="Briefcase"
    />
</template>
