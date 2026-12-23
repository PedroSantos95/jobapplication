<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import Heading from '@/components/Heading.vue';
import { t } from '@/lib/i18n';
import { edit } from '@/routes/appearance';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: t('appearance.title'),
                href: edit(),
            },
        ],
    },
});
</script>

<template>
    <Head :title="t('appearance.title')" />

    <h1 class="sr-only">{{ t('appearance.title') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="t('appearance.title')"
            :description="t('appearance.description')"
        />
        <AppearanceTabs />
    </div>
</template>
