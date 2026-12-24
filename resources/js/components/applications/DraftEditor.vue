<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CircleAlert, X } from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import EditField from '@/components/applications/EditField.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { contactFields, editableFields, toEditable } from '@/lib/applications';
import type { Draft, ScreenPart } from '@/lib/applications';
import { t } from '@/lib/i18n';
import { edit, show } from '@/routes/applications';

const props = defineProps<{
    applicationId: number;
    draft: Draft;
    /** The newest version there is now. It may grow while editing. */
    latest: number;
    approved: boolean;
    part: ScreenPart;
    /** The one the person is going through. Saving opens the next. */
    batch?: number;
}>();

const emit = defineEmits<{
    close: [];
    /** A field of this part needs attention. */
    part: [part: ScreenPart];
}>();

// Taken once. A version that arrives meanwhile must not change the form, nor
// let it save as if the person had seen it.
const version = props.draft.version;
const latest = props.latest;
const values = ref(toEditable(props.draft.content));
const original = JSON.stringify(values.value);

const form = ref<HTMLFormElement>();
const errors = ref<Record<string, string>>({});
const processing = ref(false);

const entries = ['experiences', 'projects', 'education'] as const;
const names = ['skills', 'languages', 'certifications'] as const;

const isDirty = () => JSON.stringify(values.value) !== original;
const outdated = computed(() => props.latest !== latest);

function mayLeave(): boolean {
    return !isDirty() || window.confirm(t('applications.leave_unsaved'));
}

useEventListener(window, 'beforeunload', (event) => {
    if (isDirty()) {
        event.preventDefault();
    }
});

// Not for saving, nor for the page checking on the AI.
onBeforeUnmount(
    router.on('before', ({ detail: { visit } }) => {
        if (visit.method === 'get' && !visit.async && !visit.prefetch) {
            return mayLeave();
        }
    }),
);

function submit(): void {
    router.post(
        edit(props.applicationId).url,
        { version, latest, batch: props.batch, ...values.value },
        {
            // Another application starts from the top.
            preserveScroll: props.batch === undefined ? true : 'errors',
            preserveState: props.batch === undefined ? true : 'errors',
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
            onError: (received) => void showErrors(received),
            onSuccess: () => emit('close'),
        },
    );
}

async function showErrors(received: Record<string, string>): Promise<void> {
    errors.value = received;
    const first = Object.keys(received).find((key) => key !== 'version');

    if (first !== undefined) {
        emit('part', first.split('.')[0] as ScreenPart);
    }

    await nextTick();
    const find = (selector: string) =>
        form.value?.querySelector<HTMLElement>(selector);
    (find('[aria-invalid="true"]') ?? find('[role="alert"]'))?.focus();
}

function cancel(): void {
    if (mayLeave()) {
        emit('close');
    }
}
</script>

<template>
    <form ref="form" novalidate data-test="editor" @submit.prevent="submit">
        <p class="mb-4 text-sm text-muted-foreground">
            {{ t('applications.edit_help') }}
            <template v-if="approved">{{
                t('applications.edit_from_approved')
            }}</template>
        </p>

        <Alert
            v-if="outdated || Object.keys(errors).length > 0"
            class="mb-4"
            tabindex="-1"
            data-test="not-saved"
        >
            <CircleAlert />
            <AlertTitle v-if="Object.keys(errors).length > 0">{{
                t('applications.not_saved')
            }}</AlertTitle>
            <AlertDescription class="text-foreground">
                <p v-if="errors.version">{{ errors.version }}</p>
                <p v-if="outdated">{{ t('applications.newer_arrived') }}</p>
                <p v-else-if="!errors.version">
                    {{ t('applications.fix_fields') }}
                </p>
                <a
                    v-if="outdated"
                    :href="show(applicationId).url"
                    target="_blank"
                    class="underline underline-offset-4"
                    >{{ t('applications.open_latest') }}</a
                >
            </AlertDescription>
        </Alert>

        <div class="grid items-start gap-6 lg:grid-cols-2">
            <section
                class="space-y-5 rounded-xl border p-4"
                :class="{ 'max-lg:hidden': part !== 'cv' }"
                aria-labelledby="edit-cv"
            >
                <h3 id="edit-cv" class="text-base font-medium">
                    {{ t('applications.part.cv') }}
                </h3>
                <div class="grid gap-4 sm:grid-cols-2">
                    <EditField
                        v-for="field in contactFields"
                        :key="field"
                        v-model="values.cv.contact[field]"
                        :label="t(`career_profile.field.${field}`)"
                        :error="errors[`cv.contact.${field}`]"
                    />
                </div>
                <EditField
                    v-model="values.cv.summary"
                    multiline
                    :label="t('applications.field.summary')"
                    :error="errors['cv.summary']"
                />

                <template v-for="section in entries" :key="section">
                    <fieldset
                        v-if="values.cv[section].length > 0"
                        class="space-y-4"
                    >
                        <legend
                            class="w-full border-b pb-1 text-sm font-medium"
                        >
                            {{ t(`applications.cv.${section}`) }}
                        </legend>
                        <div
                            v-for="(entry, index) in values.cv[section]"
                            :key="entry.fact_id"
                            class="space-y-3 border-b pb-4 last:border-b-0"
                            role="group"
                            :aria-label="entry[editableFields[section][0]]"
                        >
                            <EditField
                                v-for="field in editableFields[section]"
                                :key="field"
                                v-model="entry[field]"
                                :label="t(`career_profile.field.${field}`)"
                                :error="
                                    errors[`cv.${section}.${index}.${field}`]
                                "
                            />
                            <EditField
                                v-model="entry.lines"
                                multiline
                                :label="t('applications.field.lines')"
                                :help="t('applications.lines_help')"
                                :error="errors[`cv.${section}.${index}.lines`]"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                :aria-label="
                                    t('applications.remove_entry_label', {
                                        name: entry[editableFields[section][0]],
                                    })
                                "
                                @click="values.cv[section].splice(index, 1)"
                            >
                                <X />
                                {{ t('applications.remove_entry') }}
                            </Button>
                        </div>
                    </fieldset>
                </template>

                <template v-for="section in names" :key="section">
                    <fieldset
                        v-if="values.cv[section].length > 0"
                        class="space-y-3"
                    >
                        <legend
                            class="w-full border-b pb-1 text-sm font-medium"
                        >
                            {{ t(`applications.cv.${section}`) }}
                        </legend>
                        <p class="text-xs text-muted-foreground">
                            {{ t('applications.names_help') }}
                        </p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <template
                                v-for="(item, index) in values.cv[section]"
                                :key="item.fact_id"
                            >
                                <EditField
                                    v-for="field in editableFields[section]"
                                    :key="field"
                                    v-model="item[field]"
                                    :label="t(`career_profile.field.${field}`)"
                                    :error="
                                        errors[
                                            `cv.${section}.${index}.${field}`
                                        ]
                                    "
                                />
                            </template>
                        </div>
                    </fieldset>
                </template>
            </section>

            <div class="space-y-6">
                <section
                    v-for="message in ['letter', 'email'] as const"
                    :key="message"
                    class="space-y-4 rounded-xl border p-4"
                    :class="{ 'max-lg:hidden': part !== message }"
                    :aria-labelledby="`edit-${message}`"
                >
                    <h3 :id="`edit-${message}`" class="text-base font-medium">
                        {{ t(`applications.part.${message}`) }}
                    </h3>
                    <EditField
                        v-if="message === 'email'"
                        v-model="values.email.subject"
                        :label="t('applications.subject')"
                        :error="errors['email.subject']"
                    />
                    <EditField
                        v-model="values[message].greeting"
                        :label="t('applications.field.greeting')"
                        :error="errors[`${message}.greeting`]"
                    />
                    <EditField
                        v-model="values[message].body"
                        multiline
                        :label="t('applications.field.body')"
                        :help="t('applications.body_help')"
                        :error="errors[`${message}.body`]"
                    />
                    <EditField
                        v-model="values[message].closing"
                        :label="t('applications.field.closing')"
                        :error="errors[`${message}.closing`]"
                    />
                    <EditField
                        v-model="values[message].signature"
                        :label="t('applications.field.signature')"
                        :error="errors[`${message}.signature`]"
                    />
                </section>
                <slot />
            </div>
        </div>

        <!-- Above the navigation bar of a phone. -->
        <div
            class="sticky bottom-16 z-5 mt-6 flex gap-2 border-t bg-background py-3 md:bottom-0"
        >
            <Button type="submit" :disabled="processing">{{
                t('common.save')
            }}</Button>
            <Button type="button" variant="secondary" @click="cancel">{{
                t('common.cancel')
            }}</Button>
        </div>
    </form>
</template>
