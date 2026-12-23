<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { Plus, Search, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    destroy,
    run,
} from '@/actions/App/Http/Controllers/LinkedInSearchController';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import LinkedInSearchDialog from '@/components/jobs/LinkedInSearchDialog.vue';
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
import { formatMoment } from '@/lib/dates';
import { isActive, taskError } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { describeSearch, foundText, searchMessage } from '@/lib/linkedin';
import type { LinkedInSearch } from '@/lib/linkedin';
import { index as helpers } from '@/routes/helpers';
import { index as jobs } from '@/routes/jobs';
import { show as settings } from '@/routes/linkedin';
import { index } from '@/routes/linkedin-searches';

const props = defineProps<{
    searches: LinkedInSearch[];
    limit: { per_day: number; used: number };
    max_jobs: number;
    has_helper: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.jobs'), href: jobs() },
            { title: t('linkedin_search.title'), href: index() },
        ],
    },
});

const adding = ref(false);
const removing = ref<LinkedInSearch | null>(null);
const processing = ref(false);

const isRunning = (search: LinkedInSearch) =>
    search.task !== null && isActive(search.task);
const limitReached = computed(() => props.limit.used >= props.limit.per_day);

const poll = usePoll(
    3000,
    { only: ['searches', 'limit', 'linkedInPaused'] },
    { autoStart: false },
);
watch(
    () => props.searches.some(isRunning),
    (now) => (now ? poll.start() : poll.stop()),
    { immediate: true },
);

const visit = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => {
        processing.value = false;
        removing.value = null;
    },
};
</script>

<template>
    <Head :title="t('linkedin_search.title')" />

    <LinkedInSearchDialog v-model:open="adding" />

    <EmptyPage
        v-if="searches.length === 0"
        :title="t('linkedin_search.title')"
        :empty-title="t('linkedin_search.empty_title')"
        :empty-description="t('linkedin_search.empty_description')"
        :icon="Search"
    >
        <Button class="mt-4" @click="adding = true">
            <Plus />
            {{ t('linkedin_search.add') }}
        </Button>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="t('linkedin_search.title')"
                :description="
                    t('linkedin_search.description', { max: max_jobs })
                "
            />
            <Button @click="adding = true">
                <Plus />
                {{ t('linkedin_search.add') }}
            </Button>
        </div>

        <p class="text-sm text-muted-foreground" data-test="limit">
            {{
                t('linkedin_search.limit', {
                    used: limit.used,
                    max: limit.per_day,
                })
            }}
            <template v-if="limitReached">{{
                t('linkedin_search.limit_reached')
            }}</template>
            <Link
                :href="settings()"
                class="font-medium text-foreground underline underline-offset-4"
                >{{ t('linkedin_search.change_limit') }}</Link
            >
        </p>

        <p v-if="!has_helper" class="text-sm">
            {{ t('linkedin.no_helper') }}
            <Link
                :href="helpers()"
                class="font-medium underline underline-offset-4"
                >{{ t('linkedin.open_helper') }}</Link
            >
        </p>

        <ul class="divide-y rounded-xl border">
            <li
                v-for="search in searches"
                :key="search.id"
                class="flex flex-col gap-3 p-4 wrap-anywhere sm:flex-row sm:items-start sm:justify-between"
                data-test="search"
            >
                <div class="min-w-0 space-y-1">
                    <h3 class="font-medium">{{ search.keywords }}</h3>
                    <p class="text-sm text-muted-foreground">
                        {{ describeSearch(search) }}
                    </p>
                    <div aria-live="polite" class="space-y-1 text-sm">
                        <p
                            v-if="searchMessage(search)"
                            class="font-medium"
                            data-test="message"
                        >
                            {{ t(searchMessage(search)!) }}
                        </p>
                        <p
                            v-if="search.task?.error_code && !isRunning(search)"
                            class="font-medium"
                            data-test="problem"
                        >
                            {{ taskError(search.task.error_code) }}
                        </p>
                        <p v-if="foundText(search)" data-test="found">
                            {{ foundText(search) }}
                        </p>
                        <p v-if="search.has_more">
                            {{ t('linkedin_search.has_more') }}
                        </p>
                        <p v-if="search.ran_at" class="text-muted-foreground">
                            {{
                                t('linkedin_search.ran_at', {
                                    time: formatMoment(search.ran_at),
                                })
                            }}
                        </p>
                    </div>
                </div>
                <div class="flex shrink-0 gap-2">
                    <Button
                        variant="outline"
                        :disabled="
                            processing || !has_helper || isRunning(search)
                        "
                        @click="router.post(run(search.id).url, {}, visit)"
                    >
                        <Search />
                        {{ t('linkedin_search.run') }}
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :disabled="processing"
                        :aria-label="
                            t('linkedin_search.delete_named', {
                                keywords: search.keywords,
                            })
                        "
                        @click="removing = search"
                    >
                        <Trash2 />
                    </Button>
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
                    t('linkedin_search.delete_title')
                }}</DialogTitle>
                <DialogDescription>{{
                    t('linkedin_search.delete_description')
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
                    @click="
                        removing &&
                        router.delete(destroy(removing.id).url, visit)
                    "
                    >{{ t('linkedin_search.delete') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
