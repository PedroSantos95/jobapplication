<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Settings } from '@lucide/vue';
import EmptyPage from '@/components/EmptyPage.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { edit } from '@/routes/profile';
import { index } from '@/routes/settings';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.settings'), href: index() }],
    },
});
</script>

<template>
    <Head :title="t('nav.settings')" />

    <EmptyPage
        :title="t('nav.settings')"
        :empty-title="t('settings.empty_title')"
        :empty-description="t('settings.empty_description')"
        :icon="Settings"
    >
        <Button class="mt-4" variant="outline" as-child>
            <Link :href="edit()">{{ t('nav.account') }}</Link>
        </Button>
    </EmptyPage>
</template>
