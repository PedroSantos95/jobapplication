<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    BriefcaseBusiness,
    ChevronRight,
    FolderDown,
    ListTodo,
    Mail,
    MessageSquareText,
    Monitor,
    ShieldCheck,
    UserRound,
} from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { t } from '@/lib/i18n';
import { edit as admin } from '@/routes/admin/settings';
import { show as gmail } from '@/routes/gmail';
import { show as data } from '@/routes/data-exports';
import { index as helperTasks } from '@/routes/helper-tasks';
import { index as helpers } from '@/routes/helpers';
import { show as linkedIn } from '@/routes/linkedin';
import { edit } from '@/routes/profile';
import { index as savedAnswers } from '@/routes/saved-answers';
import { index } from '@/routes/settings';

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.settings'), href: index() }],
    },
});

const page = usePage();

const entries = computed(() => [
    {
        title: t('helpers.title'),
        description: t('settings.helpers_description'),
        href: helpers(),
        icon: Monitor,
    },
    {
        title: t('helper_tasks.title'),
        description: t('settings.helper_tasks_description'),
        href: helperTasks(),
        icon: ListTodo,
    },
    ...(page.props.linkedInEnabled
        ? [
              {
                  title: t('linkedin.title'),
                  description: t('settings.linkedin_description'),
                  href: linkedIn(),
                  icon: BriefcaseBusiness,
              },
          ]
        : []),
    {
        title: t('gmail.title'),
        description: t('settings.gmail_description'),
        href: gmail(),
        icon: Mail,
    },
    {
        title: t('saved_answers.title'),
        description: t('settings.saved_answers_description'),
        href: savedAnswers(),
        icon: MessageSquareText,
    },
    {
        title: t('nav.account'),
        description: t('settings.account_description'),
        href: edit(),
        icon: UserRound,
    },
    {
        title: t('data.title'),
        description: t('settings.data_description'),
        href: data(),
        icon: FolderDown,
    },
    ...(page.props.auth.user.is_admin
        ? [
              {
                  title: t('admin.title'),
                  description: t('settings.admin_description'),
                  href: admin(),
                  icon: ShieldCheck,
              },
          ]
        : []),
]);
</script>

<template>
    <Head :title="t('nav.settings')" />

    <div class="w-full max-w-3xl px-4 py-6">
        <Heading :title="t('nav.settings')" />

        <ul class="divide-y rounded-xl border">
            <li
                v-for="entry in entries"
                :key="entry.title"
                class="relative flex items-center gap-4 p-4 hover:bg-accent/50"
            >
                <component
                    :is="entry.icon"
                    class="size-5 shrink-0 text-muted-foreground"
                />
                <div class="min-w-0 flex-1">
                    <Link
                        :href="entry.href"
                        class="font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                        >{{ entry.title }}</Link
                    >
                    <p class="text-sm text-muted-foreground">
                        {{ entry.description }}
                    </p>
                </div>
                <ChevronRight class="size-4 shrink-0 text-muted-foreground" />
            </li>
        </ul>
    </div>
</template>
