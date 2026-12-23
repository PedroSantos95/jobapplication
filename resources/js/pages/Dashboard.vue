<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { House } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import { formatDay, today } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { dashboard } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.home'), href: dashboard() }],
    },
});
</script>

<template>
    <Head :title="t('nav.home')" />

    <EmptyPage
        :title="t('nav.home')"
        :description="formatDay(today())"
        :empty-title="t('home.empty_title')"
        :empty-description="t('home.empty_description')"
        :icon="House"
    />
</template>
