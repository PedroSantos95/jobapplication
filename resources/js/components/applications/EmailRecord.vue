<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { CircleAlert } from '@lucide/vue';
import { ref } from 'vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import type { SentEmail } from '@/lib/applications';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { file, settle } from '@/routes/applications';

const props = defineProps<{ applicationId: number; email: SentEmail }>();

const processing = ref(false);

function answer(sent: boolean): void {
    router.post(
        settle(props.applicationId).url,
        { sent },
        {
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <Alert v-if="email.needs_check" role="alert" data-test="email-unknown">
        <CircleAlert />
        <AlertTitle class="line-clamp-none">{{
            t('applications.email.unknown_title')
        }}</AlertTitle>
        <AlertDescription class="text-foreground">
            <p>
                {{
                    t('applications.email.unknown_help', {
                        address: email.recipient,
                        subject: email.subject,
                        time: formatMoment(email.started_at),
                    })
                }}
            </p>
            <div class="mt-2 flex flex-wrap gap-2">
                <Button
                    size="sm"
                    :disabled="processing"
                    data-test="was-sent"
                    @click="answer(true)"
                    >{{ t('applications.email.was_sent') }}</Button
                >
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="processing"
                    data-test="was-not-sent"
                    @click="answer(false)"
                    >{{ t('applications.email.was_not_sent') }}</Button
                >
            </div>
        </AlertDescription>
    </Alert>
    <section
        v-else-if="email.outcome === 'sent'"
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="sent-email"
        data-test="email-sent"
    >
        <h3 id="sent-email" class="mb-2 text-base font-medium">
            {{ t('applications.email.record') }}
        </h3>
        <dl class="grid gap-x-4 gap-y-2 sm:grid-cols-[auto_1fr]">
            <dt class="text-muted-foreground">
                {{ t('applications.email.recipient') }}
            </dt>
            <dd>{{ email.recipient }}</dd>
            <dt class="text-muted-foreground">
                {{ t('applications.email.time') }}
            </dt>
            <dd>{{ formatMoment(email.started_at) }}</dd>
            <dt class="text-muted-foreground">
                {{ t('applications.subject') }}
            </dt>
            <dd>{{ email.subject }}</dd>
            <dt class="text-muted-foreground">
                {{ t('applications.email.files') }}
            </dt>
            <dd>
                <ul class="space-y-1">
                    <li v-for="item in email.files" :key="item.document">
                        <a
                            :href="
                                file({
                                    application: applicationId,
                                    version: email.version,
                                    document: item.document,
                                }).url
                            "
                            target="_blank"
                            rel="noopener"
                            class="underline underline-offset-4"
                            >{{ item.name }}</a
                        >
                    </li>
                </ul>
            </dd>
        </dl>
    </section>
</template>
