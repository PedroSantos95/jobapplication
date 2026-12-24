<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import DeleteUser from '@/components/DeleteUser.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { show } from '@/routes/account-deletion';
import { show as data } from '@/routes/data-exports';
import { index as settings } from '@/routes/settings';

defineProps<{
    /** From the list that the deletion itself works from. */
    groups: (
        | 'account'
        | 'profile'
        | 'jobs'
        | 'applications'
        | 'answers'
        | 'gmail'
        | 'helper'
        | 'linkedin'
        | 'switched_off'
        | 'exports'
    )[];
    gmail_connected: boolean;
    helpers: { id: number; name: string; forgets: boolean }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('data.title'), href: data() },
            { title: t('delete_account.title'), href: show() },
        ],
    },
});
</script>

<template>
    <Head :title="t('delete_account.title')" />

    <div class="w-full max-w-3xl space-y-6 px-4 py-6">
        <Heading :title="t('delete_account.title')" />

        <Alert variant="destructive">
            <TriangleAlert aria-hidden="true" />
            <AlertTitle>{{ t('delete_account.warning') }}</AlertTitle>
            <AlertDescription class="space-y-2">
                <p>{{ t('delete_account.warning_text') }}</p>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="data()" class="text-foreground">{{
                        t('delete_account.export_first')
                    }}</Link>
                </Button>
            </AlertDescription>
        </Alert>

        <section class="space-y-3 rounded-xl border p-4">
            <h2 class="font-medium">{{ t('delete_account.goes_title') }}</h2>
            <dl class="space-y-3 text-sm" data-test="goes">
                <div v-for="group in groups" :key="group">
                    <dt class="font-medium">
                        {{ t(`personal_data.${group}.title`) }}
                    </dt>
                    <dd class="text-muted-foreground">
                        {{ t(`personal_data.${group}.description`) }}
                        <template v-if="group === 'gmail' && gmail_connected">
                            {{ t('delete_account.gmail_revoked') }}
                        </template>
                    </dd>
                </div>
            </dl>
        </section>

        <section class="space-y-3 rounded-xl border p-4 text-sm">
            <h2 class="text-base font-medium">
                {{ t('delete_account.stays_title') }}
            </h2>
            <ul class="list-disc space-y-1 pl-5">
                <li>{{ t('delete_account.stays_gmail') }}</li>
                <li>{{ t('delete_account.stays_sent') }}</li>
                <li>{{ t('delete_account.stays_jobs') }}</li>
                <li>{{ t('delete_account.stays_files') }}</li>
            </ul>
        </section>

        <section class="space-y-3 rounded-xl border p-4 text-sm">
            <h2 class="text-base font-medium">
                {{ t('delete_account.computer_title') }}
            </h2>
            <p>{{ t('delete_account.computer_text') }}</p>
            <template v-if="helpers.length > 0">
                <h3 class="font-medium">
                    {{ t('delete_account.computer_list') }}
                </h3>
                <ul class="space-y-2">
                    <li
                        v-for="helper in helpers"
                        :key="helper.id"
                        :data-test="helper.forgets ? 'forgets' : 'old'"
                    >
                        <span class="font-medium break-words">{{
                            helper.name
                        }}</span>
                        <span class="block text-muted-foreground">{{
                            t(
                                helper.forgets
                                    ? 'delete_account.computer_ok'
                                    : 'delete_account.computer_old',
                            )
                        }}</span>
                    </li>
                </ul>
            </template>
            <p>{{ t('delete_account.computer_by_hand') }}</p>
            <p>{{ t('delete_account.computer_program') }}</p>
        </section>

        <section
            class="space-y-4 rounded-xl border border-destructive/50 p-4"
            :aria-label="t('delete_account.title')"
        >
            <DeleteUser />
        </section>
    </div>
</template>
