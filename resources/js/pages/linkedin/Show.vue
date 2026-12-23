<script setup lang="ts">
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { CirclePause, LogIn, Play, RefreshCw, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    connect,
    disconnect,
    resume,
    updateLimits,
    updateReview,
} from '@/actions/App/Http/Controllers/LinkedInController';
import CopyCommand from '@/components/CopyCommand.vue';
import Heading from '@/components/Heading.vue';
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
import { Switch } from '@/components/ui/switch';
import { formatMoment } from '@/lib/dates';
import { forgetLinkedInCommand } from '@/lib/helpers';
import { isActive, taskError } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { taskMessage, taskProblem } from '@/lib/linkedin';
import type {
    LinkedInLimit,
    LinkedInPauseReason,
    LinkedInTask,
} from '@/lib/linkedin';
import { index as helpers } from '@/routes/helpers';
import { show } from '@/routes/linkedin';
import { index as settings } from '@/routes/settings';

const props = defineProps<{
    connected: boolean;
    checked_at: string | null;
    paused: { at: string; reason: LinkedInPauseReason } | null;
    limits: LinkedInLimit[];
    send_without_review: boolean;
    has_helper: boolean;
    task: LinkedInTask | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('linkedin.title'), href: show() },
        ],
    },
});

const processing = ref(false);
const removing = ref(false);

const message = computed(() => taskMessage(props.task));
const problem = computed(() => taskProblem(props.task));
const working = computed(() => props.task !== null && isActive(props.task));

const poll = usePoll(
    3000,
    { only: ['connected', 'checked_at', 'paused', 'limits', 'task'] },
    { autoStart: false },
);
watch(working, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});

const perDay = (use: LinkedInLimit['use']) =>
    props.limits.find((limit) => limit.use === use)?.per_day ?? 0;
const form = useForm({
    search: perDay('search'),
    application: perDay('application'),
});

function send(url: string): void {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => {
                processing.value = false;
                removing.value = false;
            },
        },
    );
}

/** The switch only moves once the server has answered. */
function saveReview(sendWithoutReview: boolean): void {
    router.put(
        updateReview().url,
        { send_without_review: sendWithoutReview },
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <Head :title="t('linkedin.title')" />

    <div class="w-full max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="t('linkedin.title')"
            :description="t('linkedin.description')"
        />

        <section
            v-if="paused"
            role="status"
            class="space-y-3 rounded-xl border border-destructive/50 p-4"
            data-test="paused"
        >
            <h3 class="flex items-center gap-2 font-medium">
                <CirclePause class="size-5 shrink-0 text-destructive" />
                {{ t('linkedin.paused_title') }}
            </h3>
            <p class="text-sm">{{ t(`linkedin.reason.${paused.reason}`) }}</p>
            <p class="text-sm text-muted-foreground">
                {{
                    t('linkedin.paused_since', {
                        time: formatMoment(paused.at),
                    })
                }}
            </p>
            <Button
                variant="outline"
                :disabled="processing"
                @click="send(resume().url)"
            >
                <Play />
                {{ t('linkedin.resume') }}
            </Button>
        </section>

        <section class="space-y-3 rounded-xl border p-4" aria-live="polite">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="font-medium">{{ t('linkedin.connection') }}</h3>
                <Badge
                    :variant="connected ? 'secondary' : 'outline'"
                    data-test="connection"
                    >{{
                        t(
                            connected
                                ? 'linkedin.connected'
                                : 'linkedin.not_connected',
                        )
                    }}</Badge
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{
                    checked_at
                        ? t('linkedin.checked_at', {
                              time: formatMoment(checked_at),
                          })
                        : t('linkedin.never_checked')
                }}
            </p>
            <p class="text-sm">{{ t('linkedin.privacy') }}</p>

            <p v-if="message" class="text-sm font-medium" data-test="message">
                {{ t(message) }}
            </p>
            <p v-else-if="problem" class="text-sm font-medium">
                {{ taskError(problem) }}
            </p>

            <p v-if="!has_helper" class="text-sm">
                {{ t('linkedin.no_helper') }}
                <Link
                    :href="helpers()"
                    class="font-medium underline underline-offset-4"
                    >{{ t('linkedin.open_helper') }}</Link
                >
            </p>
            <div v-else class="flex flex-wrap gap-2">
                <Button
                    :disabled="processing || working"
                    @click="send(connect().url)"
                >
                    <RefreshCw v-if="connected" />
                    <LogIn v-else />
                    {{ t(connected ? 'linkedin.check' : 'linkedin.connect') }}
                </Button>
                <Button
                    v-if="connected"
                    variant="outline"
                    :disabled="processing || working"
                    @click="removing = true"
                >
                    <Trash2 />
                    {{ t('linkedin.remove') }}
                </Button>
            </div>
        </section>

        <section class="space-y-4 rounded-xl border p-4">
            <div class="space-y-1">
                <h3 class="font-medium">{{ t('linkedin.limits') }}</h3>
                <p class="text-sm text-muted-foreground">
                    {{ t('linkedin.limits_description') }}
                </p>
            </div>
            <form
                class="space-y-4"
                @submit.prevent="
                    form.submit(updateLimits(), { preserveScroll: true })
                "
            >
                <div class="grid gap-4 sm:grid-cols-2">
                    <div
                        v-for="limit in limits"
                        :key="limit.use"
                        class="grid content-start gap-2"
                    >
                        <Label :for="`limit-${limit.use}`">{{
                            t(`linkedin.limit.${limit.use}`)
                        }}</Label>
                        <Input
                            :id="`limit-${limit.use}`"
                            v-model="form[limit.use]"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            :max="limit.max"
                            required
                            :aria-describedby="`limit-${limit.use}-used`"
                        />
                        <p
                            :id="`limit-${limit.use}-used`"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                t('linkedin.limit_used', {
                                    used: limit.used,
                                    max: limit.max,
                                })
                            }}
                        </p>
                        <InputError :message="form.errors[limit.use]" />
                    </div>
                </div>
                <Button :disabled="form.processing">{{
                    t('common.save')
                }}</Button>
            </form>
        </section>

        <section class="space-y-3 rounded-xl border p-4">
            <h3 class="font-medium">{{ t('linkedin.review') }}</h3>
            <div class="flex items-center justify-between gap-4">
                <Label for="send-without-review">{{
                    t('linkedin.send_without_review')
                }}</Label>
                <Switch
                    id="send-without-review"
                    :model-value="send_without_review"
                    :disabled="processing"
                    aria-describedby="send-without-review-description"
                    @update:model-value="saveReview"
                />
            </div>
            <p
                id="send-without-review-description"
                class="text-sm text-muted-foreground"
            >
                {{ t('linkedin.send_without_review_description') }}
            </p>
        </section>
    </div>

    <Dialog v-model:open="removing">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('linkedin.remove_title') }}</DialogTitle>
                <DialogDescription>{{
                    t('linkedin.remove_description')
                }}</DialogDescription>
            </DialogHeader>
            <div class="space-y-2">
                <p class="text-sm text-muted-foreground">
                    {{ t('linkedin.remove_command') }}
                </p>
                <CopyCommand :command="forgetLinkedInCommand" />
            </div>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="processing"
                    @click="send(disconnect().url)"
                    >{{ t('linkedin.remove') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
