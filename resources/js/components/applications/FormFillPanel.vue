<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleAlert, ClipboardList, FilePen } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { Readiness } from '@/lib/applications';
import { fillProblem, fillStage, leftToAnswer } from '@/lib/formFill';
import type { FormFill } from '@/lib/formFill';
import { t } from '@/lib/i18n';
import { kit } from '@/routes/applications';
import { destroy, store } from '@/routes/form-fills';
import { index as helpers } from '@/routes/helpers';

const props = defineProps<{
    applicationId: number;
    fill: FormFill;
    helper: Readiness['helper'];
}>();

const processing = ref(false);
const stage = computed(() => fillStage(props.fill));
const working = computed(
    () => stage.value === 'queued' || stage.value === 'running',
);
const problem = computed(() => fillProblem(props.fill));
const left = computed(() =>
    props.fill.result === null ? [] : leftToAnswer(props.fill.result),
);

const options = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4 text-sm"
        aria-labelledby="form-fill-title"
        data-test="form-fill"
    >
        <h3 id="form-fill-title" class="text-base font-medium">
            {{ t('kit.title') }}
        </h3>

        <div aria-live="polite" class="space-y-4 empty:hidden">
            <p
                v-if="working"
                class="flex items-start gap-2"
                data-test="form-fill-working"
            >
                <Spinner class="mt-0.5" />
                {{ t(`form_fill.${stage as 'queued' | 'running'}`) }}
            </p>
            <Alert v-else-if="problem" data-test="form-fill-problem">
                <CircleAlert />
                <AlertDescription class="text-foreground">{{
                    problem
                }}</AlertDescription>
            </Alert>
            <p
                v-else-if="stage === 'open'"
                class="font-medium"
                data-test="form-fill-done"
            >
                {{ t('form_fill.outcome.filled') }}
            </p>
        </div>

        <p v-if="stage === 'start'">{{ t('form_fill.help') }}</p>
        <p v-if="stage === 'queued'" class="text-muted-foreground">
            {{
                helper === 'ready'
                    ? t('form_fill.one_window')
                    : t('applications.helper_away')
            }}
        </p>
        <p v-if="stage === 'failed'">{{ t('form_fill.by_hand') }}</p>

        <template v-if="fill.result?.outcome === 'filled' && !working">
            <Alert v-if="fill.result.captcha" data-test="form-fill-captcha">
                <CircleAlert />
                <AlertDescription class="text-foreground">{{
                    t('form_fill.captcha')
                }}</AlertDescription>
            </Alert>

            <div class="grid items-start gap-6 lg:grid-cols-2">
                <div>
                    <h4 class="font-medium">{{ t('form_fill.left') }}</h4>
                    <p class="text-muted-foreground">
                        {{
                            left.length > 0
                                ? t('form_fill.left_help')
                                : t('form_fill.none_left')
                        }}
                    </p>
                    <ul
                        v-if="left.length > 0"
                        class="mt-2 divide-y rounded-lg border"
                        data-test="form-fill-left"
                    >
                        <li
                            v-for="(item, index) in left"
                            :key="index"
                            class="flex flex-wrap items-center gap-2 p-3"
                        >
                            <span class="whitespace-pre-line">{{
                                item.question || t('form_fill.unnamed')
                            }}</span>
                            <Badge v-if="item.required" variant="secondary">{{
                                t('form_fill.required')
                            }}</Badge>
                        </li>
                    </ul>
                </div>

                <div
                    v-if="
                        fill.result.files.length + fill.result.filled.length > 0
                    "
                >
                    <h4 class="font-medium">{{ t('form_fill.filled') }}</h4>
                    <ul
                        class="mt-2 divide-y rounded-lg border"
                        data-test="form-fill-filled"
                    >
                        <li
                            v-for="file in fill.result.files"
                            :key="file"
                            class="p-3"
                        >
                            {{ t(`applications.part.${file}`) }}
                            <span class="text-muted-foreground"
                                >({{ t('form_fill.file') }})</span
                            >
                        </li>
                        <li
                            v-for="(item, index) in fill.result.filled"
                            :key="index"
                            class="p-3 whitespace-pre-line"
                        >
                            {{ item.question || t('form_fill.unnamed') }}
                            <span
                                v-if="item.source === 'saved'"
                                class="text-muted-foreground"
                                >({{ t('form_fill.saved') }})</span
                            >
                        </li>
                    </ul>
                </div>
            </div>
        </template>

        <p v-if="stage === 'open'" class="text-muted-foreground">
            {{ t('form_fill.again_help') }}
        </p>
        <p v-if="helper === 'none' && !working" data-test="form-fill-no-helper">
            {{ t('form_fill.no_helper') }}
            <Link
                :href="helpers()"
                class="font-medium underline underline-offset-4"
                >{{ t('applications.open_helper') }}</Link
            >
        </p>

        <div class="flex flex-wrap gap-2">
            <Button
                v-if="working"
                variant="outline"
                :disabled="processing"
                data-test="form-fill-cancel"
                @click="router.delete(destroy(applicationId).url, options)"
                >{{ t('common.cancel') }}</Button
            >
            <Button
                v-else
                :variant="stage === 'start' ? 'default' : 'outline'"
                :disabled="processing || helper === 'none'"
                data-test="form-fill-start"
                @click="router.post(store(applicationId).url, {}, options)"
            >
                <FilePen />
                {{
                    stage === 'start'
                        ? t('form_fill.start')
                        : t('form_fill.again')
                }}
            </Button>
            <Button
                v-if="!working"
                :variant="stage === 'failed' ? 'default' : 'outline'"
                as-child
            >
                <Link :href="kit(applicationId)" data-test="form-fill-kit">
                    <ClipboardList />
                    {{ t('form_fill.kit') }}
                </Link>
            </Button>
        </div>
    </section>
</template>
