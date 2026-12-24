<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Bookmark, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    destroy,
    open as openSearch,
    store,
} from '@/actions/App/Http/Controllers/SavedJobSearchController';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { isSameSearch } from '@/lib/jobs';
import type { JobFilters, SavedSearch } from '@/lib/jobs';

const props = defineProps<{
    searches: SavedSearch[];
    filters: JobFilters;
    /** By search. Not there until they are counted. */
    counts?: Record<number, number>;
}>();

const saving = ref(false);
const form = useForm({ name: '' });
const current = computed(() =>
    props.searches.find((search) =>
        isSameSearch(search.filters, props.filters),
    ),
);
const canSave = computed(
    () => !current.value && Object.keys(props.filters).length > 0,
);

watch(saving, () => {
    form.reset();
    form.clearErrors();
});

function newJobs(search: SavedSearch): string {
    const count = props.counts?.[search.id] ?? 0;

    if (count === 0) {
        return '';
    }

    return count === 1
        ? t('jobs.search.new_one')
        : t('jobs.search.new', { count });
}

function save(): void {
    form.transform((data) => ({ ...data, filters: props.filters })).submit(
        store(),
        { preserveScroll: true, onSuccess: () => (saving.value = false) },
    );
}
</script>

<template>
    <div
        v-if="searches.length > 0 || canSave"
        class="mb-4 flex flex-wrap items-center gap-2"
    >
        <ul
            v-if="searches.length > 0"
            class="contents"
            :aria-label="t('jobs.search.list')"
        >
            <li v-for="search in searches" :key="search.id" class="max-w-full">
                <Button
                    :variant="
                        current?.id === search.id ? 'secondary' : 'outline'
                    "
                    size="sm"
                    class="max-w-full"
                    :aria-current="current?.id === search.id || undefined"
                    data-test="saved-search"
                    @click="router.post(openSearch(search.id).url)"
                >
                    <Bookmark />
                    <span class="truncate">{{ search.name }}</span>
                    <Badge v-if="newJobs(search)">{{ newJobs(search) }}</Badge>
                </Button>
            </li>
        </ul>
        <Button
            v-if="canSave"
            variant="ghost"
            size="sm"
            data-test="save-search"
            @click="saving = true"
        >
            <Bookmark />
            {{ t('jobs.search.save') }}
        </Button>
        <Button
            v-if="current"
            variant="ghost"
            size="sm"
            @click="
                router.delete(destroy(current.id).url, { preserveScroll: true })
            "
        >
            <Trash2 />
            {{ t('jobs.search.delete') }}
        </Button>

        <Dialog v-model:open="saving">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ t('jobs.search.save') }}</DialogTitle>
                    <DialogDescription>{{
                        t('jobs.search.save_description')
                    }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="save">
                    <div class="grid gap-2">
                        <Label for="saved-search-name">{{
                            t('jobs.search.name')
                        }}</Label>
                        <Input
                            id="saved-search-name"
                            v-model="form.name"
                            maxlength="100"
                            required
                            :placeholder="t('jobs.search.name_example')"
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <DialogFooter class="gap-2">
                        <DialogClose as-child>
                            <Button type="button" variant="secondary">{{
                                t('common.cancel')
                            }}</Button>
                        </DialogClose>
                        <Button :disabled="form.processing">{{
                            t('common.save')
                        }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
