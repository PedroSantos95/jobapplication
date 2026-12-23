<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import { t } from '@/lib/i18n';
import { index } from '@/routes/applications';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});
</script>

<template>
    <Head :title="t('nav.applications')" />

    <EmptyPage
        :title="t('nav.applications')"
        :empty-title="t('applications.empty_title')"
        :empty-description="t('applications.empty_description')"
        :icon="ClipboardList"
    />
</template>
