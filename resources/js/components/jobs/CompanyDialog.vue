<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { look, store } from '@/actions/App/Http/Controllers/CompanyController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { foundText } from '@/lib/companies';
import type { FoundCompany } from '@/lib/companies';
import { t } from '@/lib/i18n';

type Result =
    | { status: 'found'; company: FoundCompany }
    | { status: 'failed'; message: string };

const open = defineModel<boolean>('open', { required: true });

const url = ref('');
const error = ref<string>();
const found = ref<FoundCompany>();
const saving = ref(false);
const reader = useHttp<{ url: string }, Result>({ url: '' });

watch(open, (isOpen) => {
    if (!isOpen) {
        reader.cancel();

        return;
    }

    url.value = '';
    error.value = undefined;
    found.value = undefined;
});

// What was found is only about the address it was found at.
watch(url, () => {
    error.value = undefined;
    found.value = undefined;
});

async function check(): Promise<void> {
    const address = url.value;
    error.value = undefined;
    reader.url = address;

    try {
        const result = await reader.post(look().url);

        if (!open.value || url.value !== address) {
            return;
        }

        if (result.status === 'found') {
            found.value = result.company;
        } else {
            error.value = result.message;
        }
    } catch {
        if (open.value && url.value === address) {
            error.value = reader.errors.url ?? t('companies.look_error');
        }
    }
}

function follow(): void {
    router.post(
        store().url,
        { url: url.value },
        {
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
            onSuccess: () => (open.value = false),
            onError: (errors) => {
                found.value = undefined;
                error.value = errors.url;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <form
                class="grid gap-4"
                novalidate
                @submit.prevent="found ? follow() : check()"
            >
                <DialogHeader>
                    <DialogTitle>{{ t('companies.follow') }}</DialogTitle>
                    <DialogDescription>{{
                        t('companies.follow_description')
                    }}</DialogDescription>
                </DialogHeader>
                <div class="grid gap-2">
                    <Label for="company-url">{{ t('companies.url') }}</Label>
                    <Input
                        id="company-url"
                        v-model="url"
                        inputmode="url"
                        autocomplete="off"
                        maxlength="2048"
                        :placeholder="t('companies.url_example')"
                        :disabled="reader.processing || saving"
                        :aria-invalid="error !== undefined"
                        aria-describedby="company-url-error"
                    />
                    <InputError id="company-url-error" :message="error" />
                </div>
                <div aria-live="polite">
                    <div
                        v-if="found"
                        class="rounded-lg border p-3 text-sm wrap-anywhere"
                        data-test="found-company"
                    >
                        <p class="font-medium">{{ found.name }}</p>
                        <p class="text-muted-foreground">
                            {{ t(`jobs.source.${found.source}`) }}
                        </p>
                        <p class="mt-1">{{ foundText(found) }}</p>
                    </div>
                </div>
                <DialogFooter>
                    <Button v-if="found" type="submit" :disabled="saving">
                        <Spinner v-if="saving" />
                        {{ t('companies.follow') }}
                    </Button>
                    <Button
                        v-else
                        type="submit"
                        :disabled="reader.processing || url.trim() === ''"
                    >
                        <Spinner v-if="reader.processing" />
                        {{ t('companies.look') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
