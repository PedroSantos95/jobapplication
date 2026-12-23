<script setup lang="ts">
import { Head, router, usePoll } from '@inertiajs/vue3';
import { Building2, ExternalLink, Plus } from '@lucide/vue';
import { ref, watch } from 'vue';
import { destroy } from '@/actions/App/Http/Controllers/CompanyController';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import CompanyDialog from '@/components/jobs/CompanyDialog.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { companySummary } from '@/lib/companies';
import type { Company } from '@/lib/companies';
import { t } from '@/lib/i18n';
import { index } from '@/routes/companies';
import { index as jobs } from '@/routes/jobs';

const props = defineProps<{ companies: Company[] }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.jobs'), href: jobs() },
            { title: t('companies.title'), href: index() },
        ],
    },
});

const adding = ref(false);
const removing = ref<Company | null>(null);
const processing = ref(false);

const poll = usePoll(4000, { only: ['companies'] }, { autoStart: false });
watch(
    () => props.companies.some((company) => company.importing),
    (now) => (now ? poll.start() : poll.stop()),
    { immediate: true },
);

function unfollow(company: Company): void {
    router.delete(destroy(company.id).url, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => {
            processing.value = false;
            removing.value = null;
        },
    });
}
</script>

<template>
    <Head :title="t('companies.title')" />

    <CompanyDialog v-model:open="adding" />

    <EmptyPage
        v-if="companies.length === 0"
        :title="t('companies.title')"
        :empty-title="t('companies.empty_title')"
        :empty-description="t('companies.empty_description')"
        :icon="Building2"
    >
        <Button class="mt-4" @click="adding = true">
            <Plus />
            {{ t('companies.follow') }}
        </Button>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-x-4">
            <Heading
                :title="t('companies.title')"
                :description="t('companies.description')"
            />
            <Button class="mb-6" @click="adding = true">
                <Plus />
                {{ t('companies.follow') }}
            </Button>
        </div>

        <ul class="divide-y rounded-xl border">
            <li
                v-for="company in companies"
                :key="company.id"
                class="flex flex-col gap-3 p-4 wrap-anywhere sm:flex-row sm:items-start sm:justify-between"
                data-test="company"
            >
                <div class="min-w-0 space-y-1 text-sm">
                    <h3 class="text-base font-medium">{{ company.name }}</h3>
                    <p class="text-muted-foreground">
                        {{ companySummary(company) }}
                    </p>
                    <p
                        v-if="company.importing"
                        class="flex items-center gap-2"
                        role="status"
                    >
                        <Spinner />
                        {{ t('companies.importing') }}
                    </p>
                    <p
                        v-else-if="company.problem"
                        class="text-destructive"
                        data-test="problem"
                    >
                        {{ t(`companies.problem.${company.problem}`) }}
                        {{ t('companies.problem_kept') }}
                    </p>
                </div>
                <div class="flex shrink-0 flex-wrap gap-2">
                    <Button variant="outline" size="sm" as-child>
                        <a
                            :href="company.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            :aria-label="
                                t('companies.open_page_named', {
                                    company: company.name,
                                })
                            "
                        >
                            <ExternalLink />
                            {{ t('companies.open_page') }}
                        </a>
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="processing"
                        :aria-label="
                            t('companies.unfollow_named', {
                                company: company.name,
                            })
                        "
                        @click="removing = company"
                        >{{ t('companies.unfollow') }}</Button
                    >
                </div>
            </li>
        </ul>
    </div>

    <Dialog
        :open="removing !== null"
        @update:open="(open) => open || (removing = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('companies.unfollow_title', {
                        company: removing?.name ?? '',
                    })
                }}</DialogTitle>
                <DialogDescription>{{
                    t('companies.unfollow_description')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="processing"
                    @click="removing && unfollow(removing)"
                    >{{ t('companies.unfollow') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
