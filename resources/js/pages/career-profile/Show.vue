<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { UserRound } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import { t } from '@/lib/i18n';
import { show } from '@/routes/career-profile';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.career_profile'), href: show() }],
    },
});
</script>

<template>
    <Head :title="t('nav.career_profile')" />

    <EmptyPage
        :title="t('nav.career_profile')"
        :empty-title="t('career_profile.empty_title')"
        :empty-description="t('career_profile.empty_description')"
        :icon="UserRound"
    />
</template>
