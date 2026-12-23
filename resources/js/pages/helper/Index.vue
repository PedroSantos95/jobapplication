<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { ListTodo, Monitor, Plus, Sparkles, Trash2 } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
    check,
    destroy,
    storeCode,
    updateAi,
} from '@/actions/App/Http/Controllers/HelperController';
import AiSelect from '@/components/AiSelect.vue';
import CopyCommand from '@/components/CopyCommand.vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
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
import type { AiChoice, AiName } from '@/lib/ai';
import { formatMoment } from '@/lib/dates';
import {
    aiStatusTexts,
    hasNewHelper,
    linkCommand,
    startCommand,
} from '@/lib/helpers';
import type { Helper, LinkCode } from '@/lib/helpers';
import { t } from '@/lib/i18n';
import { index as tasks } from '@/routes/helper-tasks';
import { index } from '@/routes/helpers';
import { index as settings } from '@/routes/settings';

const props = defineProps<{ helpers: Helper[]; ai: AiChoice }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('helpers.title'), href: index() },
        ],
    },
});

const processing = ref(false);
const removing = ref<Helper | null>(null);
const linking = ref<(LinkCode & { command: string; known: number[] }) | null>(
    null,
);
const expired = ref(false);
let expiry: ReturnType<typeof setTimeout> | undefined;

const linked = computed(
    () =>
        linking.value !== null &&
        hasNewHelper(props.helpers, linking.value.known),
);
const waiting = computed(
    () => linking.value !== null && !linked.value && !expired.value,
);

const defaultAi = computed({
    get: () => props.ai.default,
    set: (ai: AiName) => router.put(updateAi().url, { ai }, progress),
});

// So the computer shows up by itself once the code is used.
const poll = usePoll(3000, { only: ['helpers', 'ai'] }, { autoStart: false });
watch(waiting, (now) => (now ? poll.start() : poll.stop()));
onBeforeUnmount(() => clearTimeout(expiry));

const progress = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => {
        processing.value = false;
        removing.value = null;
    },
};

function requestCode(): void {
    const known = props.helpers.map((helper) => helper.id);

    router.post(
        storeCode().url,
        {},
        {
            ...progress,
            onFlash: (flash) => {
                const code = flash.helperLinkCode as LinkCode | undefined;

                if (!code) {
                    return;
                }

                clearTimeout(expiry);
                expired.value = false;
                expiry = setTimeout(
                    () => (expired.value = true),
                    new Date(code.expires_at).getTime() - Date.now(),
                );
                linking.value = {
                    ...code,
                    command: linkCommand(window.location.origin),
                    known,
                };
            },
        },
    );
}

function details(helper: Helper): string {
    return [
        helper.last_seen_at
            ? t('helpers.last_seen', {
                  time: formatMoment(helper.last_seen_at),
              })
            : t('helpers.never_seen'),
        helper.version && t('helpers.version', { version: helper.version }),
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>

<template>
    <Head :title="t('helpers.title')" />

    <EmptyPage
        v-if="helpers.length === 0 && linking === null"
        :title="t('helpers.title')"
        :description="t('helpers.description')"
        :empty-title="t('helpers.empty_title')"
        :empty-description="t('helpers.empty_description')"
        :icon="Monitor"
    >
        <Button class="mt-4" :disabled="processing" @click="requestCode">
            <Plus />
            {{ t('helpers.link') }}
        </Button>
    </EmptyPage>

    <div v-else class="w-full max-w-3xl px-4 py-6">
        <Heading
            :title="t('helpers.title')"
            :description="t('helpers.description')"
        />

        <section
            v-if="linking"
            class="mb-6 space-y-3 rounded-xl border p-4"
            aria-live="polite"
            data-test="link-code"
        >
            <template v-if="linked">
                <p class="text-sm">{{ t('helpers.code_linked') }}</p>
                <CopyCommand :command="startCommand" />
            </template>
            <p v-else-if="expired" class="text-sm">
                {{ t('helpers.code_expired') }}
            </p>
            <template v-else>
                <h3 class="font-medium">{{ t('helpers.code_title') }}</h3>
                <p class="text-sm text-muted-foreground">
                    {{ t('helpers.code_description') }}
                </p>
                <CopyCommand :command="linking.command" />
                <p
                    class="text-center font-mono text-3xl font-semibold tracking-widest"
                >
                    {{ linking.code }}
                </p>
                <p class="text-center text-sm text-muted-foreground">
                    {{
                        t('helpers.code_expires', {
                            time: formatMoment(linking.expires_at),
                        })
                    }}
                </p>
            </template>
        </section>

        <ul v-if="helpers.length > 0" class="divide-y rounded-xl border">
            <li
                v-for="helper in helpers"
                :key="helper.id"
                class="flex items-center gap-4 p-4"
                data-test="helper"
            >
                <Monitor class="size-5 shrink-0 text-muted-foreground" />
                <div class="min-w-0 flex-1 wrap-anywhere">
                    <p class="font-medium">{{ helper.name }}</p>
                    <p class="text-sm text-muted-foreground">
                        {{ details(helper) }}
                    </p>
                    <p
                        v-for="text in aiStatusTexts(helper)"
                        :key="text"
                        class="text-sm"
                        data-test="ai-status"
                    >
                        {{ text }}
                    </p>
                </div>
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="
                        t('helpers.remove_name', { name: helper.name })
                    "
                    :disabled="processing"
                    @click="removing = helper"
                >
                    <Trash2 />
                </Button>
            </li>
        </ul>

        <AiSelect
            v-if="helpers.length > 0"
            id="default-ai"
            v-model="defaultAi"
            class="mt-6 max-w-sm"
            :ai="ai"
            :label="t('ai.default')"
            :help="t('ai.default_help')"
            all
        />

        <div class="mt-4 flex flex-wrap gap-2">
            <Button
                v-if="helpers.length > 0"
                :disabled="processing"
                @click="router.post(check().url, {}, progress)"
            >
                <Sparkles />
                {{ t('helpers.check') }}
            </Button>
            <Button
                variant="outline"
                :disabled="processing"
                @click="requestCode"
            >
                <Plus />
                {{ t('helpers.link') }}
            </Button>
            <Button v-if="helpers.length > 0" variant="ghost" as-child>
                <Link :href="tasks()">
                    <ListTodo />
                    {{ t('helper_tasks.title') }}
                </Link>
            </Button>
        </div>
    </div>

    <Dialog
        :open="removing !== null"
        @update:open="(open) => !open && (removing = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('helpers.remove_title') }}</DialogTitle>
                <DialogDescription class="wrap-anywhere">{{
                    t('helpers.remove_description', {
                        name: removing?.name ?? '',
                    })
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
                        router.delete(destroy(removing.id).url, progress)
                    "
                    >{{ t('helpers.remove') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
