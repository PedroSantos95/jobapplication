<script setup lang="ts">
import { Head, router, usePoll } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    FileText,
    RotateCcw,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ImportForm from '@/components/career-profile/ImportForm.vue';
import ProposalSection from '@/components/career-profile/ProposalSection.vue';
import Heading from '@/components/Heading.vue';
import TaskAiChange from '@/components/TaskAiChange.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { Spinner } from '@/components/ui/spinner';
import type { AiChoice } from '@/lib/ai';
import { stoppedReason } from '@/lib/applications';
import type { Readiness } from '@/lib/applications';
import type { CareerFact, CareerFactKind } from '@/lib/careerFacts';
import type { CareerImport, Proposal } from '@/lib/careerImport';
import { isActive } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import {
    destroy,
    destroyFile,
    file,
    retry,
    show,
} from '@/routes/career-imports';
import { show as profile } from '@/routes/career-profile';

const props = defineProps<{
    import: CareerImport | null;
    proposals: Proposal[];
    facts: CareerFact[];
    helper: Readiness['helper'];
    ai: AiChoice;
    maxKilobytes: number;
    maxMegabytes: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: t('nav.career_profile'), href: profile() },
            { title: t('career_import.title'), href: show() },
        ],
    },
});

const sections: CareerFactKind[] = [
    'contact',
    'summary',
    'experience',
    'education',
    'skill',
    'language',
    'certification',
    'project',
    'link',
    'preferences',
];

const deletingFile = ref(false);
const finishing = ref(false);
const processing = ref(false);

const task = computed(() => props.import?.task ?? null);
const working = computed(() => task.value !== null && isActive(task.value));
const stopped = computed(() =>
    props.import?.read ? null : stoppedReason(task.value),
);

const poll = usePoll(4000, {}, { autoStart: false });
watch(working, (now) => (now ? poll.start() : poll.stop()), {
    immediate: true,
});

const options = {
    preserveScroll: true,
    onStart: () => (processing.value = true),
    onFinish: () => {
        processing.value = false;
        deletingFile.value = false;
        finishing.value = false;
    },
};
</script>

<template>
    <Head :title="t('career_import.title')" />

    <div class="w-full max-w-5xl px-4 py-6">
        <Heading
            :title="t('career_import.title')"
            :description="t('career_import.description')"
        />

        <ImportForm
            v-if="props.import === null"
            :helper="helper"
            :ai="ai"
            :max-kilobytes="maxKilobytes"
            :max-megabytes="maxMegabytes"
        />

        <template v-else>
            <div class="mb-6 flex flex-wrap items-center gap-2">
                <template v-if="props.import.file_name">
                    <Button variant="outline" class="max-w-full" as-child>
                        <!-- Not an Inertia visit: the answer is a file. -->
                        <a
                            :href="file(props.import.id).url"
                            :aria-label="
                                t('career_import.download', {
                                    name: props.import.file_name,
                                })
                            "
                        >
                            <FileText />
                            <span class="truncate">{{
                                props.import.file_name
                            }}</span>
                        </a>
                    </Button>
                    <Button variant="outline" @click="deletingFile = true">
                        <Trash2 />
                        {{ t('career_import.delete_file') }}
                    </Button>
                </template>
                <Button variant="outline" @click="finishing = true">{{
                    t('career_import.finish')
                }}</Button>
            </div>

            <div aria-live="polite">
                <Alert v-if="working" data-test="working">
                    <Spinner />
                    <AlertDescription class="text-foreground">
                        <p>
                            {{
                                task?.state === 'running'
                                    ? t('career_import.task_running')
                                    : t('career_import.task_queued')
                            }}
                        </p>
                        <p
                            v-if="
                                task?.state === 'queued' && helper !== 'ready'
                            "
                        >
                            {{ t('applications.helper_away') }}
                        </p>
                        <p>{{ t('career_import.can_leave') }}</p>
                        <TaskAiChange v-if="task" :task="task" />
                    </AlertDescription>
                </Alert>
                <Alert v-else-if="!props.import.read" data-test="stopped">
                    <CircleAlert />
                    <AlertTitle class="line-clamp-none">{{
                        t('career_import.task_stopped')
                    }}</AlertTitle>
                    <AlertDescription>
                        <p v-if="stopped">{{ stopped }}</p>
                        <Button
                            v-if="task?.can_retry"
                            size="sm"
                            variant="outline"
                            class="mt-2"
                            :disabled="processing"
                            @click="
                                router.post(
                                    retry(props.import.id).url,
                                    {},
                                    options,
                                )
                            "
                        >
                            <RotateCcw />
                            {{ t('helper_tasks.retry') }}
                        </Button>
                        <p v-else>{{ t('career_import.start_over') }}</p>
                        <TaskAiChange v-if="task" :task="task" />
                    </AlertDescription>
                </Alert>
                <Alert
                    v-else-if="proposals.length === 0"
                    data-test="nothing-left"
                >
                    <CircleCheck />
                    <AlertTitle class="line-clamp-none">{{
                        t('career_import.nothing_found')
                    }}</AlertTitle>
                    <AlertDescription>{{
                        t('career_import.nothing_found_text')
                    }}</AlertDescription>
                </Alert>
                <p v-else class="text-sm text-muted-foreground">
                    {{ t('career_import.review') }}
                </p>
            </div>

            <ProposalSection
                v-for="kind in sections"
                :key="kind"
                :import-id="props.import.id"
                :kind="kind"
                :proposals="proposals"
                :facts="facts"
            />

            <Dialog v-model:open="deletingFile">
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{{
                            t('career_import.delete_file_title')
                        }}</DialogTitle>
                        <DialogDescription>{{
                            t('career_import.delete_file_text')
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
                                router.delete(
                                    destroyFile(props.import.id).url,
                                    options,
                                )
                            "
                            >{{ t('career_import.delete_file') }}</Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog v-model:open="finishing">
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{{
                            t('career_import.finish_title')
                        }}</DialogTitle>
                        <DialogDescription>{{
                            t('career_import.finish_text')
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
                                router.delete(
                                    destroy(props.import.id).url,
                                    options,
                                )
                            "
                            >{{ t('career_import.finish') }}</Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </template>
    </div>
</template>
