<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    readLink,
    show,
    store,
} from '@/actions/App/Http/Controllers/JobPostingController';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { dayOf, formatDay } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { formatSalary, workModes } from '@/lib/jobs';
import type { ReadJob } from '@/lib/jobs';

type ReadResult =
    | { status: 'read'; job: ReadJob }
    | { status: 'existing'; id: number }
    | { status: 'failed'; message: string };

const open = defineModel<boolean>('open', { required: true });

const textFields = ['title', 'company', 'location'] as const;
const formFields = [...textFields, 'work_mode', 'description'] as const;
const requiredFields = ['title', 'company', 'description'] as const;

const url = ref('');
const values = ref(emptyValues());
const errors = ref<Record<string, string>>({});
const saving = ref(false);
const notice = ref<{ ok: boolean; message: string }>();
/** What the last page said, and the link it was read from. */
const read = ref<{ url: string; job: ReadJob }>();
/** The last link we tried to read. */
const triedUrl = ref('');

const reader = useHttp<{ url: string }, ReadResult>({ url: '' });

function emptyValues(): Record<(typeof formFields)[number], string> {
    return {
        title: '',
        company: '',
        location: '',
        work_mode: '',
        description: '',
    };
}

watch(open, (isOpen) => {
    if (!isOpen) {
        reader.cancel();

        return;
    }

    url.value = '';
    values.value = emptyValues();
    errors.value = {};
    notice.value = undefined;
    read.value = undefined;
    triedUrl.value = '';
});

/** Data from the page that has no field, only for the link it came from. */
const extra = computed(() => {
    if (!read.value || read.value.url !== url.value.trim()) {
        return undefined;
    }

    const { job } = read.value;

    return {
        country: job.country,
        contract_type: job.contract_type,
        salary_min: job.salary_min,
        salary_max: job.salary_max,
        salary_currency: job.salary_currency,
        salary_period: job.salary_period,
        language: job.language,
        published_at: job.published_at,
        expires_at: job.expires_at,
    };
});

const extraRows = computed(() => {
    const job = extra.value;

    if (!job) {
        return [];
    }

    return [
        {
            label: t('jobs.field.contract_type'),
            value:
                job.contract_type &&
                t(`jobs.contract_type.${job.contract_type}`),
        },
        { label: t('jobs.field.salary'), value: formatSalary(job) },
        {
            label: t('jobs.field.published_at'),
            value: job.published_at && formatDay(dayOf(job.published_at)),
        },
        {
            label: t('jobs.field.expires_at'),
            value: job.expires_at && formatDay(dayOf(job.expires_at)),
        },
    ].filter((row) => row.value);
});

async function readPage(): Promise<void> {
    const link = url.value.trim();
    const previous = read.value?.job;

    errors.value = {};
    notice.value = undefined;
    triedUrl.value = link;
    reader.url = link;

    try {
        const result = await reader.post(readLink().url);

        // Closed, or changed to another link, while the page was being read.
        if (!open.value || url.value.trim() !== link) {
            return;
        }

        if (result.status === 'existing') {
            open.value = false;
            router.visit(show(result.id).url);

            return;
        }

        if (result.status === 'failed') {
            notice.value = { ok: false, message: result.message };

            return;
        }

        // Keep what the person wrote. Replace what an earlier page filled in.
        for (const field of formFields) {
            const current = values.value[field];

            if (current === '' || current === previous?.[field]) {
                values.value[field] = result.job[field] ?? '';
            }
        }

        read.value = { url: link, job: result.job };

        const complete = requiredFields.every((field) => values.value[field]);
        notice.value = {
            ok: complete,
            message: t(complete ? 'jobs.read_done' : 'jobs.read_incomplete'),
        };
    } catch {
        if (!open.value) {
            return;
        }

        if (reader.errors.url) {
            errors.value = { url: reader.errors.url };
        } else {
            notice.value = { ok: false, message: t('jobs.read_error') };
        }
    }
}

function submit(): void {
    if (reader.processing || saving.value) {
        return;
    }

    const link = url.value.trim();
    const onlyLink =
        link !== '' && requiredFields.every((field) => !values.value[field]);

    if (onlyLink && triedUrl.value !== link) {
        void readPage();

        return;
    }

    router.post(
        store().url,
        { ...extra.value, ...values.value, url: link },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
            onError: (received) => (errors.value = received),
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <!-- A click outside must not throw away what was typed. -->
        <DialogScrollContent class="sm:max-w-2xl" @interact-outside.prevent>
            <DialogHeader>
                <DialogTitle>{{ t('jobs.add') }}</DialogTitle>
                <DialogDescription>{{
                    t('jobs.add_description')
                }}</DialogDescription>
            </DialogHeader>

            <form
                class="grid min-w-0 gap-5"
                novalidate
                @submit.prevent="submit"
            >
                <div class="grid gap-2">
                    <Label for="job-url">
                        {{ t('jobs.field.url') }}
                        <span class="font-normal text-muted-foreground"
                            >({{ t('career_profile.optional') }})</span
                        >
                    </Label>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <Input
                            id="job-url"
                            v-model="url"
                            type="url"
                            inputmode="url"
                            autocomplete="off"
                            :aria-invalid="Boolean(errors.url)"
                            :aria-describedby="
                                errors.url ? 'job-url-error' : 'job-url-help'
                            "
                        />
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="!url.trim() || reader.processing"
                            @click="readPage"
                        >
                            <Spinner v-if="reader.processing" />
                            {{
                                reader.processing
                                    ? t('jobs.reading')
                                    : t('jobs.read')
                            }}
                        </Button>
                    </div>
                    <InputError id="job-url-error" :message="errors.url" />
                    <p
                        v-if="!errors.url"
                        id="job-url-help"
                        class="text-xs text-muted-foreground"
                    >
                        {{ t('jobs.read_help') }}
                    </p>
                </div>

                <div aria-live="polite" :class="{ hidden: !notice }">
                    <Alert v-if="notice" data-test="job-read-notice">
                        <CircleCheck v-if="notice.ok" />
                        <CircleAlert v-else />
                        <AlertDescription class="text-foreground">{{
                            notice.message
                        }}</AlertDescription>
                    </Alert>
                </div>

                <div v-for="name in textFields" :key="name" class="grid gap-2">
                    <Label :for="`job-${name}`">
                        {{ t(`jobs.field.${name}`) }}
                        <span
                            v-if="name === 'location'"
                            class="font-normal text-muted-foreground"
                            >({{ t('career_profile.optional') }})</span
                        >
                    </Label>
                    <Input
                        :id="`job-${name}`"
                        v-model="values[name]"
                        autocomplete="off"
                        :aria-invalid="Boolean(errors[name])"
                        :aria-describedby="
                            errors[name] ? `job-${name}-error` : undefined
                        "
                    />
                    <InputError
                        :id="`job-${name}-error`"
                        :message="errors[name]"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="job-work_mode">
                        {{ t('jobs.field.work_mode') }}
                        <span class="font-normal text-muted-foreground"
                            >({{ t('career_profile.optional') }})</span
                        >
                    </Label>
                    <OptionSelect
                        id="job-work_mode"
                        v-model="values.work_mode"
                        :options="workModes"
                        clearable
                    />
                    <InputError :message="errors.work_mode" />
                </div>

                <div class="grid gap-2">
                    <Label for="job-description">{{
                        t('jobs.field.description')
                    }}</Label>
                    <Textarea
                        id="job-description"
                        v-model="values.description"
                        class="max-h-80 min-h-40"
                        :aria-invalid="Boolean(errors.description)"
                        :aria-describedby="
                            errors.description
                                ? 'job-description-error'
                                : undefined
                        "
                    />
                    <InputError
                        id="job-description-error"
                        :message="errors.description"
                    />
                </div>

                <section
                    v-if="extraRows.length > 0"
                    class="rounded-lg border p-4"
                    data-test="job-extra"
                >
                    <h3 class="mb-3 text-sm font-medium">
                        {{ t('jobs.also_read') }}
                    </h3>
                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div v-for="row in extraRows" :key="row.label">
                            <dt class="text-xs text-muted-foreground">
                                {{ row.label }}
                            </dt>
                            <dd class="text-sm">{{ row.value }}</dd>
                        </div>
                    </dl>
                </section>

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="open = false"
                        >{{ t('common.cancel') }}</Button
                    >
                    <Button
                        type="submit"
                        :disabled="saving || reader.processing"
                        >{{ t('common.save') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogScrollContent>
    </Dialog>
</template>
