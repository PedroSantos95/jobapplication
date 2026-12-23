<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { CircleAlert, FileText, Send } from '@lucide/vue';
import { watch } from 'vue';
import ConnectGmail from '@/components/gmail/ConnectGmail.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { EmailFile } from '@/lib/applications';
import type { GmailStatus } from '@/lib/gmail';
import { t } from '@/lib/i18n';
import { file, index, send, show } from '@/routes/applications';

const props = defineProps<{
    application: { id: number; job_title: string; job_company: string };
    version: number;
    subject: string;
    message: string;
    files: EmailFile[];
    /** Addresses found in the advert, which anyone could have written. */
    suggestions: string[];
    gmail: GmailStatus;
    left_today: number;
    daily_limit: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});

const form = useForm({ recipient: '', confirmed: false });
/** Set by the server, for a problem that is not in a field. */
const problem = () => (form.errors as Record<string, string>).send;

const confirmation = () =>
    form.recipient === ''
        ? t('applications.email.confirm_empty')
        : t('applications.email.confirm', { address: form.recipient });

// The confirmation is about one address.
watch(
    () => form.recipient,
    () => (form.confirmed = false),
);

function submit(): void {
    if (form.processing) {
        return;
    }

    form.transform((data) => ({ ...data, version: props.version })).post(
        send(props.application.id).url,
        {
            preserveScroll: 'errors',
            preserveState: 'errors',
            // Trying again is another decision.
            onError: () => (form.confirmed = false),
        },
    );
}
</script>

<template>
    <Head :title="t('applications.email.title')" />

    <div class="w-full max-w-3xl px-4 py-6 wrap-anywhere">
        <Heading
            :title="t('applications.email.title')"
            :description="`${application.job_title}, ${application.job_company}`"
        />

        <section
            v-if="gmail !== 'ready'"
            class="mb-6 rounded-xl border p-4"
            aria-labelledby="gmail"
        >
            <h3 id="gmail" class="mb-2 text-base font-medium">
                {{ t('applications.email.connect_first') }}
            </h3>
            <ConnectGmail :status="gmail" :application-id="application.id" />
        </section>

        <form class="space-y-6" @submit.prevent="submit">
            <div v-if="gmail === 'ready'" class="grid gap-2">
                <Label for="recipient">{{
                    t('applications.email.recipient')
                }}</Label>
                <Input
                    id="recipient"
                    v-model="form.recipient"
                    type="email"
                    required
                    maxlength="254"
                    autocomplete="off"
                    :disabled="form.processing"
                    :aria-invalid="Boolean(form.errors.recipient)"
                    aria-describedby="recipient-error"
                />
                <InputError
                    id="recipient-error"
                    role="alert"
                    :message="form.errors.recipient"
                />
                <div
                    v-if="suggestions.length > 0"
                    class="space-y-2 text-sm"
                    data-test="suggestions"
                >
                    <p class="text-muted-foreground">
                        {{ t('applications.email.suggestions') }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="address in suggestions"
                            :key="address"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-auto min-h-8 whitespace-normal"
                            :disabled="form.processing"
                            :aria-label="
                                t('applications.email.use_address', { address })
                            "
                            @click="form.recipient = address"
                            >{{ address }}</Button
                        >
                    </div>
                </div>
            </div>

            <section
                class="space-y-4 rounded-xl border p-4 text-sm"
                aria-labelledby="email-message"
                data-test="message"
            >
                <h3 id="email-message" class="text-base font-medium">
                    {{ t('applications.email.message', { version }) }}
                </h3>
                <p>
                    <span class="text-muted-foreground"
                        >{{ t('applications.subject') }}:</span
                    >
                    {{ subject }}
                </p>
                <p class="leading-relaxed whitespace-pre-line">{{ message }}</p>
                <div>
                    <p class="mb-2 text-muted-foreground">
                        {{ t('applications.email.files') }}
                    </p>
                    <ul class="space-y-2">
                        <li v-for="item in files" :key="item.document">
                            <a
                                :href="
                                    file({
                                        application: application.id,
                                        version,
                                        document: item.document,
                                    }).url
                                "
                                target="_blank"
                                rel="noopener"
                                class="inline-flex items-start gap-2 underline underline-offset-4"
                            >
                                <FileText
                                    class="mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                {{ item.name }}
                            </a>
                        </li>
                    </ul>
                </div>
            </section>

            <template v-if="gmail === 'ready'">
                <div class="grid gap-2">
                    <Label for="confirmed" class="flex items-start gap-3">
                        <Checkbox
                            id="confirmed"
                            v-model="form.confirmed"
                            class="mt-0.5"
                            :disabled="form.processing || form.recipient === ''"
                            :aria-label="confirmation()"
                            aria-describedby="confirmed-error"
                        />
                        <!-- The checkbox reads its label only once, so it
                             also gets the text that names the address. -->
                        <span class="leading-normal">{{ confirmation() }}</span>
                    </Label>
                    <InputError
                        id="confirmed-error"
                        role="alert"
                        :message="form.errors.confirmed"
                    />
                </div>

                <Alert v-if="problem()" role="alert" data-test="problem">
                    <CircleAlert />
                    <AlertDescription class="text-foreground">{{
                        problem()
                    }}</AlertDescription>
                </Alert>

                <p class="text-sm text-muted-foreground">
                    {{
                        left_today === 0
                            ? t('gmail.error.daily_limit', {
                                  limit: daily_limit,
                              })
                            : t('applications.email.sender_help', {
                                  left: left_today,
                                  limit: daily_limit,
                              })
                    }}
                </p>
            </template>

            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="gmail === 'ready'"
                    type="submit"
                    data-test="send"
                    :disabled="
                        form.processing || !form.confirmed || left_today === 0
                    "
                >
                    <Spinner v-if="form.processing" />
                    <Send v-else />
                    {{
                        form.processing
                            ? t('applications.email.sending')
                            : t('applications.email.send')
                    }}
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="show(application.id)">{{
                        t('common.back')
                    }}</Link>
                </Button>
            </div>
        </form>
    </div>
</template>
