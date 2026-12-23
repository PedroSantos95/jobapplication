<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleAlert } from '@lucide/vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { canAsk } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { show as profile } from '@/routes/career-profile';
import { index as helpers } from '@/routes/helpers';

/** What stands between the person and a request to the AI. */
defineProps<{ readiness: Readiness }>();
</script>

<template>
    <Alert v-if="readiness.missing.length > 0" data-test="not-ready">
        <CircleAlert />
        <AlertTitle class="line-clamp-none">{{
            t('applications.missing_title')
        }}</AlertTitle>
        <AlertDescription>
            <ul class="list-disc space-y-1 pl-4">
                <li v-for="item in readiness.missing" :key="item">
                    {{ t(`career_profile.missing.${item}`) }}
                </li>
            </ul>
            <Button variant="outline" size="sm" class="mt-2" as-child>
                <Link :href="profile()">{{
                    t('applications.open_profile')
                }}</Link>
            </Button>
        </AlertDescription>
    </Alert>

    <Alert v-if="readiness.helper === 'none'" data-test="no-helper">
        <CircleAlert />
        <AlertTitle class="line-clamp-none">{{
            t('applications.no_helper_title')
        }}</AlertTitle>
        <AlertDescription>
            <p>{{ t('applications.no_helper_description') }}</p>
            <Button variant="outline" size="sm" class="mt-2" as-child>
                <Link :href="helpers()">{{
                    t('applications.open_helper')
                }}</Link>
            </Button>
        </AlertDescription>
    </Alert>

    <Alert
        v-if="canAsk(readiness) && readiness.helper === 'away'"
        data-test="helper-away"
    >
        <CircleAlert />
        <AlertDescription class="text-foreground">{{
            t('applications.helper_away')
        }}</AlertDescription>
    </Alert>
</template>
