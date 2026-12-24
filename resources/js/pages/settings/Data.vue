<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatSize } from '@/lib/dataExport';
import type { DataExport } from '@/lib/dataExport';
import { formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { show as deletion } from '@/routes/account-deletion';
import { download, show, store } from '@/routes/data-exports';
import { index as settings } from '@/routes/settings';

const props = defineProps<{
    export: DataExport | null;
    keep_days: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.settings'), href: settings() },
            { title: t('data.title'), href: show() },
        ],
    },
});

const processing = ref(false);
const preparing = computed(() => props.export?.state === 'preparing');
const poll = usePoll(4000, { only: ['export'] }, { autoStart: false });
watch(preparing, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});

function ask(): void {
    router.post(
        store().url,
        {},
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <Head :title="t('data.title')" />

    <div class="w-full max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="t('data.title')"
            :description="t('data.description')"
        />

        <section class="space-y-4 rounded-xl border p-4">
            <h2 class="font-medium">{{ t('data_export.title') }}</h2>
            <p class="text-sm">{{ t('data_export.description') }}</p>
            <p class="text-sm">{{ t('data_export.secrets') }}</p>

            <div
                v-if="props.export"
                class="rounded-lg bg-muted p-3 text-sm"
                role="status"
                :data-test="`export-${props.export.state}`"
            >
                <p v-if="preparing" class="flex items-start gap-2">
                    <Spinner class="mt-0.5 shrink-0" />
                    {{ t('data_export.preparing') }}
                </p>
                <p v-else-if="props.export.state === 'failed'">
                    {{ t('data_export.failed') }}
                </p>
                <p v-else>
                    {{
                        t('data_export.ready', {
                            time: formatMoment(props.export.expires_at ?? ''),
                        })
                    }}
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button v-if="props.export?.state === 'ready'" as-child>
                    <a
                        :href="download(props.export.id).url"
                        data-test="download"
                    >
                        <Download aria-hidden="true" />
                        {{
                            t('data_export.download', {
                                size: formatSize(props.export.size ?? 0),
                            })
                        }}
                    </a>
                </Button>
                <Button
                    v-if="!preparing"
                    :variant="
                        props.export?.state === 'ready' ? 'outline' : 'default'
                    "
                    :disabled="processing"
                    data-test="request-export"
                    @click="ask"
                    >{{
                        t(
                            props.export
                                ? 'data_export.again'
                                : 'data_export.request',
                        )
                    }}</Button
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{ t('data_export.kept', { days: keep_days }) }}
            </p>
        </section>

        <section class="space-y-4 rounded-xl border p-4">
            <h2 class="font-medium">{{ t('delete_account.title') }}</h2>
            <p class="text-sm">{{ t('delete_account.description') }}</p>
            <Button variant="outline" as-child>
                <Link :href="deletion()" data-test="delete-user-button">{{
                    t('delete_account.open')
                }}</Link>
            </Button>
        </section>
    </div>
</template>
