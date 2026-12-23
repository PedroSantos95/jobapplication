<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { store } from '@/actions/App/Http/Controllers/LinkedInSearchController';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { postedWithin } from '@/lib/linkedin';

const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    keywords: '',
    location: '',
    remote: false,
    posted_within: 'any',
});

watch(open, (now) => {
    if (now) {
        form.reset();
        form.clearErrors();
    }
});

function save(): void {
    form.transform((data) => ({
        ...data,
        posted_within: data.posted_within === 'any' ? null : data.posted_within,
    })).submit(store(), { onSuccess: () => (open.value = false) });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('linkedin_search.add') }}</DialogTitle>
                <DialogDescription>{{
                    t('linkedin_search.add_description')
                }}</DialogDescription>
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="save">
                <div class="grid gap-2">
                    <Label for="search-keywords">{{
                        t('linkedin_search.keywords')
                    }}</Label>
                    <Input
                        id="search-keywords"
                        v-model="form.keywords"
                        maxlength="200"
                        required
                    />
                    <InputError :message="form.errors.keywords" />
                </div>
                <div class="grid gap-2">
                    <Label for="search-location">{{
                        t('linkedin_search.location')
                    }}</Label>
                    <Input
                        id="search-location"
                        v-model="form.location"
                        maxlength="100"
                        :placeholder="t('linkedin_search.location_example')"
                    />
                    <InputError :message="form.errors.location" />
                </div>
                <div class="grid gap-2">
                    <Label for="search-posted">{{
                        t('linkedin_search.posted_within')
                    }}</Label>
                    <OptionSelect
                        id="search-posted"
                        v-model="form.posted_within"
                        :options="postedWithin"
                    />
                    <InputError :message="form.errors.posted_within" />
                </div>
                <div class="flex items-center gap-2">
                    <Checkbox id="search-remote" v-model="form.remote" />
                    <Label for="search-remote">{{
                        t('linkedin_search.remote')
                    }}</Label>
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
</template>
