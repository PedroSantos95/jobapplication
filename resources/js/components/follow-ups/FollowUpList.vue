<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import StatusDialog from '@/components/applications/StatusDialog.vue';
import ReminderDialog from '@/components/follow-ups/ReminderDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    automaticData,
    choicesFor,
    followUpKey,
    followUpTime,
    isAutomatic,
} from '@/lib/followUps';
import type { FollowUp, ReminderChoice } from '@/lib/followUps';
import { t } from '@/lib/i18n';
import { show } from '@/routes/applications';
import { automatic, update } from '@/routes/reminders';

const props = defineProps<{
    title: string;
    items: FollowUp[];
    empty: string;
    /** On the page of the application, which already says all about it. */
    single?: boolean;
}>();

const heading = ref<HTMLElement>();
const deciding = ref(false);

/** The reminder is gone, so say where the keyboard goes next. */
function focusHeading(): void {
    void nextTick(() => heading.value?.focus());
}

defineExpose({ focusHeading });

const chosenKey = ref<string>();
const chosen = computed(() =>
    props.items.find((item) => followUpKey(item) === chosenKey.value),
);
const postponing = ref(false);
const changing = ref(false);

const labels = {
    done: 'follow_ups.done',
    postponed: 'follow_ups.postpone',
    dismissed: 'follow_ups.dismiss',
} as const;

function decide(item: FollowUp, choice: ReminderChoice): void {
    chosenKey.value = followUpKey(item);

    if (choice === 'postponed') {
        postponing.value = true;

        return;
    }

    router.visit(
        isAutomatic(item)
            ? automatic(item.application.id)
            : update(item.reminder_id ?? 0),
        {
            data: { choice, ...automaticData(item) },
            preserveScroll: true,
            preserveState: true,
            onStart: () => (deciding.value = true),
            onSuccess: focusHeading,
            onFinish: () => (deciding.value = false),
        },
    );
}

function change(item: FollowUp): void {
    chosenKey.value = followUpKey(item);
    changing.value = true;
}

function actionLabel(action: string, item: FollowUp): string {
    return t('follow_ups.action_label', {
        action,
        kind: item.note ?? t(`follow_ups.kind.${item.kind}`),
        name: item.application.job_title,
    });
}
</script>

<template>
    <section
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="follow-ups"
        data-test="follow-ups"
    >
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3
                    id="follow-ups"
                    ref="heading"
                    tabindex="-1"
                    class="text-base font-medium outline-none"
                >
                    {{ title }}
                </h3>
                <slot name="description" />
            </div>
            <slot name="actions" />
        </div>

        <p v-if="items.length === 0" class="text-muted-foreground">
            {{ empty }}
        </p>
        <ul v-else class="divide-y">
            <li
                v-for="item in items"
                :key="followUpKey(item)"
                class="flex flex-col gap-3 py-3 wrap-anywhere first:pt-0 last:pb-0 md:flex-row md:items-center md:justify-between"
                :data-test="`follow-up-${item.kind}`"
            >
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge
                            :variant="
                                item.kind === 'interview'
                                    ? 'default'
                                    : 'secondary'
                            "
                            >{{ t(`follow_ups.kind.${item.kind}`) }}</Badge
                        >
                        <span class="text-muted-foreground">{{
                            followUpTime(item)
                        }}</span>
                    </div>
                    <p v-if="!single">
                        <Link
                            :href="show(item.application.id)"
                            class="font-medium underline-offset-4 hover:underline"
                            >{{ item.application.job_title }}</Link
                        >
                        · {{ item.application.job_company }}
                    </p>
                    <p v-if="item.note" class="whitespace-pre-line">
                        {{ item.note }}
                    </p>
                    <p v-if="item.kind === 'close'">
                        {{ t('follow_ups.close_help') }}
                    </p>
                </div>
                <div
                    v-if="item.kind !== 'interview'"
                    class="flex flex-wrap gap-2 md:shrink-0"
                >
                    <Button
                        v-if="isAutomatic(item) && !single"
                        size="sm"
                        :variant="item.kind === 'close' ? 'default' : 'outline'"
                        :aria-label="
                            t('applications.status.change_label', {
                                name: item.application.job_title,
                            })
                        "
                        @click="change(item)"
                        >{{ t('applications.status.change') }}</Button
                    >
                    <Button
                        v-for="choice in choicesFor(item)"
                        :key="choice"
                        size="sm"
                        variant="outline"
                        :disabled="deciding"
                        :aria-label="actionLabel(t(labels[choice]), item)"
                        :data-test="choice"
                        @click="decide(item, choice)"
                        >{{ t(labels[choice]) }}</Button
                    >
                </div>
            </li>
        </ul>

        <ReminderDialog
            v-model:open="postponing"
            :postponing="chosen"
            @saved="focusHeading"
        />
        <StatusDialog
            v-if="chosen"
            v-model:open="changing"
            :application="chosen.application"
            @opener-gone="focusHeading"
        />
    </section>
</template>
