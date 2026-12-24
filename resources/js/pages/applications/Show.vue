<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import {
    Briefcase,
    CircleAlert,
    CircleCheck,
    ClipboardList,
    ExternalLink,
    ListChecks,
    Lock,
    Pencil,
    RotateCcw,
    Send,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import ApprovalPanel from '@/components/applications/ApprovalPanel.vue';
import ApplicationHistory from '@/components/applications/ApplicationHistory.vue';
import DraftChecks from '@/components/applications/DraftChecks.vue';
import DraftCv from '@/components/applications/DraftCv.vue';
import DraftEditor from '@/components/applications/DraftEditor.vue';
import DraftFiles from '@/components/applications/DraftFiles.vue';
import DraftMessage from '@/components/applications/DraftMessage.vue';
import EmailRecord from '@/components/applications/EmailRecord.vue';
import FormFillPanel from '@/components/applications/FormFillPanel.vue';
import FormSummary from '@/components/applications/FormSummary.vue';
import ReviewBar from '@/components/applications/ReviewBar.vue';
import JobAdvert from '@/components/applications/JobAdvert.vue';
import LinkedInPanel from '@/components/applications/LinkedInPanel.vue';
import PartTabs from '@/components/applications/PartTabs.vue';
import PrepareDialog from '@/components/applications/PrepareDialog.vue';
import SendingCheck from '@/components/applications/SendingCheck.vue';
import SentQuestion from '@/components/applications/SentQuestion.vue';
import StatusDialog from '@/components/applications/StatusDialog.vue';
import FollowUpList from '@/components/follow-ups/FollowUpList.vue';
import ReminderDialog from '@/components/follow-ups/ReminderDialog.vue';
import Heading from '@/components/Heading.vue';
import TaskAiChange from '@/components/TaskAiChange.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { AiChoice, TaskAi } from '@/lib/ai';
import { closedNotice, stoppedReason } from '@/lib/applications';
import type {
    Application,
    ApplicationHistory as History,
    Approval,
    Draft,
    DraftVersion,
    Readiness,
    ScreenPart,
    SentEmail,
} from '@/lib/applications';
import type { Review } from '@/lib/batches';
import { formatMoment } from '@/lib/dates';
import type { FollowUp } from '@/lib/followUps';
import { fillStage } from '@/lib/formFill';
import type { FormFill } from '@/lib/formFill';
import { isActive } from '@/lib/helperTasks';
import type { HelperTask } from '@/lib/helperTasks';
import { t } from '@/lib/i18n';
import { stageOf } from '@/lib/linkedInApply';
import type { LinkedInSubmission, SubmittedForm } from '@/lib/linkedInApply';
import {
    again,
    email as emailPage,
    index,
    kit,
    restore,
    show,
} from '@/routes/applications';
import { show as showJob } from '@/routes/jobs';

const props = defineProps<{
    application: Application;
    task: (Pick<HelperTask, 'id' | 'state' | 'error_code'> & TaskAi) | null;
    versions: DraftVersion[];
    approval: Approval | null;
    draft: Draft | null;
    readiness: Readiness;
    ai: AiChoice;
    history: History;
    /** The automatic reminder, when it is time, and the open ones of the person. */
    follow_ups: FollowUp[];
    /** Whether this installation can send from Gmail. */
    can_email: boolean;
    email: SentEmail | null;
    /** Null when it has nothing to do with LinkedIn now. */
    linkedin: LinkedInSubmission | null;
    /** Null when there is no form of a company to fill in now. */
    form_fill: FormFill | null;
    /** `unknown` when only the person can find out if the form was sent. */
    form_sending: 'now' | 'unknown' | null;
    submitted_form: SubmittedForm | null;
    /** While going through the applications of a batch. */
    review: Review | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});

const asking = ref(false);
const changing = ref(false);
const addingReminder = ref(false);
const reminders = ref<InstanceType<typeof FollowUpList>>();
const working = computed(() => props.task !== null && isActive(props.task));
const stopped = computed(() => stoppedReason(props.task));

/** Goes with each request and link, so the review goes on. */
const inReview = computed(() =>
    props.review === null ? {} : { batch: props.review.batch },
);
/** Whether the screen shows what the person has to decide about. */
const deciding = computed(
    () =>
        props.review !== null &&
        props.application.state === 'in_review' &&
        !working.value &&
        isLatest.value,
);

const latest = computed(() => props.versions[0]?.version ?? 0);
const isLatest = computed(() => props.draft?.version === latest.value);

const part = ref<ScreenPart>('cv');
const editing = ref(false);
const processing = ref(false);
const page = ref<HTMLElement>();

/** The buttons change places, so say where the keyboard goes next. */
async function setEditing(now: boolean): Promise<void> {
    editing.value = now;

    // The advert has nothing to change.
    if (now && part.value === 'job') {
        part.value = 'cv';
    }

    await nextTick();
    const inputs = page.value?.querySelectorAll<HTMLElement>(
        now
            ? '[data-test="editor"] input'
            : '[data-test="edit"], [data-test="review-edit"]',
    );
    // On a phone the other parts are hidden.
    [...(inputs ?? [])].find((input) => input.offsetParent !== null)?.focus();
}

function focusHistory(): void {
    page.value?.querySelector<HTMLElement>('#history')?.focus();
}

/** The link itself opens the tab, and this one shows what to copy. */
function openKit(): void {
    router.visit(kit(props.application.id, { query: { opened: 1 } }));
}

function restoreShown(): void {
    router.post(
        restore(props.application.id).url,
        {
            version: props.draft?.version,
            latest: latest.value,
            ...inReview.value,
        },
        {
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
        },
    );
}

const linkedInStage = computed(() =>
    props.linkedin === null ? 'start' : stageOf(props.linkedin),
);
/** The form is far down the page, so say at the top that it waits. */
const linkedInWaits = computed(() =>
    linkedInStage.value === 'questions' || linkedInStage.value === 'review'
        ? linkedInStage.value
        : null,
);
const formStage = computed(() =>
    props.form_fill === null ? 'start' : fillStage(props.form_fill),
);
const poll = usePoll(4000, {}, { autoStart: false });
/** The helper or another tab may be sending it now. */
const sending = computed(
    () =>
        props.application.state === 'sending' &&
        !props.email?.needs_check &&
        props.form_sending !== 'unknown',
);
watch(
    () =>
        working.value ||
        sending.value ||
        linkedInStage.value === 'queued' ||
        linkedInStage.value === 'running' ||
        formStage.value === 'queued' ||
        formStage.value === 'running',
    (now) => (now ? poll.start() : poll.stop()),
    { immediate: true },
);
</script>

<template>
    <Head :title="application.job_title" />

    <div ref="page" class="w-full max-w-6xl px-4 py-6 wrap-anywhere">
        <Heading
            :title="application.job_title"
            :description="application.job_company"
        />

        <div class="mb-6 flex flex-wrap items-center gap-2">
            <Badge variant="secondary" data-test="state">
                <CircleCheck v-if="approval" />
                {{ t(`applications.state.${application.state}`) }}
            </Badge>
            <Button v-if="can_email && approval && !editing" as-child>
                <Link :href="emailPage(application.id)" data-test="email">
                    <Send />
                    {{ t('applications.email.open') }}
                </Link>
            </Button>
            <Button
                v-if="approval && !editing"
                :variant="can_email || form_fill ? 'outline' : 'default'"
                as-child
            >
                <a
                    v-if="application.form_url"
                    :href="application.form_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    data-test="open-form"
                    @click="openKit"
                >
                    <ExternalLink />
                    {{ t('kit.open') }}
                </a>
                <Link v-else :href="kit(application.id)" data-test="open-form">
                    <ClipboardList />
                    {{ t('kit.open') }}
                </Link>
            </Button>
            <Button
                v-if="
                    draft &&
                    isLatest &&
                    application.editable &&
                    !editing &&
                    !deciding
                "
                :variant="approval ? 'outline' : 'default'"
                data-test="edit"
                @click="setEditing(true)"
            >
                <Pencil />
                {{ t('applications.edit') }}
            </Button>
            <Button
                v-if="application.job_posting_id !== null"
                variant="outline"
                as-child
            >
                <Link :href="showJob(application.job_posting_id)">
                    <Briefcase />
                    {{ t('applications.view_job') }}
                </Link>
            </Button>
            <Button
                v-if="!working && !editing && application.editable"
                variant="outline"
                @click="asking = true"
            >
                <RotateCcw />
                {{ t('applications.again') }}
            </Button>
            <Button
                v-if="application.next_states.length > 0 && !editing"
                variant="outline"
                data-test="change-status"
                @click="changing = true"
            >
                <ListChecks />
                {{ t('applications.status.change') }}
            </Button>
        </div>

        <StatusDialog
            v-model:open="changing"
            :application="application"
            @opener-gone="focusHistory"
        />

        <PrepareDialog
            v-model:open="asking"
            :title="t('applications.again')"
            :description="t('applications.again_description')"
            :url="again(application.id, { query: inReview }).url"
            :language="application.language"
            :readiness="readiness"
            :ai="ai"
            :can-request="versions.length > 0"
        />

        <SendingCheck
            v-if="form_sending === 'unknown'"
            :application-id="application.id"
            :job-url="application.job_url"
        />
        <Alert v-else-if="!application.editable" class="mb-6" data-test="sent">
            <Spinner v-if="form_sending === 'now'" />
            <Lock v-else />
            <AlertDescription class="text-foreground">{{
                closedNotice(application.state)
            }}</AlertDescription>
        </Alert>
        <Alert
            v-else-if="linkedInWaits && !editing"
            class="mb-6"
            data-test="linkedin-waits"
        >
            <CircleAlert />
            <AlertDescription class="text-foreground">
                <p>{{ t(`linkedin_apply.${linkedInWaits}_title`) }}</p>
                <Button variant="outline" size="sm" class="mt-2" as-child>
                    <a v-if="isLatest" href="#linkedin">{{
                        t('linkedin_apply.go')
                    }}</a>
                    <Link v-else :href="show(application.id)">{{
                        t('linkedin_apply.go')
                    }}</Link>
                </Button>
            </AlertDescription>
        </Alert>

        <EmailRecord
            v-if="email"
            class="mb-6"
            :application-id="application.id"
            :email="email"
        />

        <template v-if="form_fill && approval && !editing">
            <!-- The window is open, so they may have sent it from there. -->
            <SentQuestion
                v-if="formStage === 'open'"
                class="mb-6"
                :application-id="application.id"
                :seen="application.last_change"
                via="website"
            />
            <FormFillPanel
                class="mb-6"
                :application-id="application.id"
                :fill="form_fill"
                :helper="readiness.helper"
            />
        </template>

        <div aria-live="polite">
            <Alert v-if="working" class="mb-6" data-test="working">
                <Spinner />
                <AlertDescription class="text-foreground">
                    <p>
                        {{
                            task?.state === 'running'
                                ? t('applications.task_running')
                                : t('applications.task_queued')
                        }}
                    </p>
                    <p
                        v-if="
                            task?.state === 'queued' &&
                            readiness.helper !== 'ready'
                        "
                    >
                        {{ t('applications.helper_away') }}
                    </p>
                    <TaskAiChange v-if="task" :task="task" />
                </AlertDescription>
            </Alert>
            <Alert v-else-if="stopped" class="mb-6" data-test="stopped">
                <CircleAlert />
                <AlertTitle class="line-clamp-none">{{
                    t('applications.task_stopped')
                }}</AlertTitle>
                <AlertDescription>
                    <p>{{ stopped }}</p>
                    <TaskAiChange v-if="task" :task="task" />
                </AlertDescription>
            </Alert>
        </div>

        <nav
            v-if="versions.length > 1 && !editing"
            class="mb-6 flex flex-wrap gap-2"
            :aria-label="t('applications.versions')"
        >
            <Button
                v-for="item in versions"
                :key="item.version"
                :variant="
                    item.version === draft?.version ? 'secondary' : 'ghost'
                "
                size="sm"
                class="h-auto flex-col items-start gap-0 py-1.5"
                as-child
            >
                <Link
                    :href="
                        show(application.id, {
                            query: { version: item.version, ...inReview },
                        })
                    "
                    :aria-current="
                        item.version === draft?.version ? 'page' : undefined
                    "
                >
                    <span>{{
                        t('applications.version', { version: item.version })
                    }}</span>
                    <span class="text-xs font-normal text-muted-foreground">{{
                        t('applications.version_details', {
                            author:
                                item.edited_from === null
                                    ? t('applications.version_ai')
                                    : t('applications.version_edited', {
                                          version: item.edited_from,
                                      }),
                            language: t(
                                `applications.language.${item.language}`,
                            ),
                            time: formatMoment(item.created_at),
                        })
                    }}</span>
                    <span
                        v-if="item.request"
                        class="text-left text-xs font-normal whitespace-normal text-muted-foreground"
                        >{{
                            t('applications.version_request', {
                                request: item.request,
                            })
                        }}</span
                    >
                </Link>
            </Button>
        </nav>

        <template v-if="draft">
            <Alert v-if="!isLatest" class="mb-6" data-test="old-version">
                <CircleAlert />
                <AlertDescription class="text-foreground">
                    <p>{{ t('applications.old_version') }}</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" as-child>
                            <Link
                                :href="
                                    show(application.id, { query: inReview })
                                "
                                >{{ t('applications.open_newest') }}</Link
                            >
                        </Button>
                        <Button
                            v-if="application.editable"
                            variant="outline"
                            size="sm"
                            :disabled="processing"
                            @click="restoreShown"
                            >{{ t('applications.use_version') }}</Button
                        >
                    </div>
                </AlertDescription>
            </Alert>

            <DraftChecks
                class="mb-6"
                :missing-requirements="draft.content.missing_requirements"
                :checks="draft.checks"
            />

            <PartTabs v-model="part" />

            <DraftEditor
                v-if="editing"
                :application-id="application.id"
                :draft="draft"
                :latest="latest"
                :approved="approval !== null"
                :part="part"
                :batch="review?.batch"
                @close="setEditing(false)"
                @part="part = $event"
            >
                <JobAdvert
                    :class="{ 'max-lg:hidden': part !== 'job' }"
                    :description="application.job_description"
                />
            </DraftEditor>

            <div v-else class="grid items-start gap-6 lg:grid-cols-2">
                <section
                    class="rounded-xl border p-4"
                    :class="{ 'max-lg:hidden': part !== 'cv' }"
                    aria-labelledby="draft-cv"
                >
                    <h3 id="draft-cv" class="mb-4 text-base font-medium">
                        {{ t('applications.part.cv') }}
                    </h3>
                    <DraftCv :draft="draft" data-test="draft-cv" />
                </section>

                <div class="space-y-6">
                    <section
                        class="rounded-xl border p-4"
                        :class="{ 'max-lg:hidden': part !== 'letter' }"
                        aria-labelledby="draft-letter"
                    >
                        <h3
                            id="draft-letter"
                            class="mb-4 text-base font-medium"
                        >
                            {{ t('applications.part.letter') }}
                        </h3>
                        <DraftMessage
                            :message="draft.content.letter"
                            data-test="draft-letter"
                        />
                    </section>

                    <section
                        class="rounded-xl border p-4"
                        :class="{ 'max-lg:hidden': part !== 'email' }"
                        aria-labelledby="draft-email"
                    >
                        <h3 id="draft-email" class="mb-4 text-base font-medium">
                            {{ t('applications.part.email') }}
                        </h3>
                        <p class="mb-4 text-sm">
                            <span class="text-muted-foreground"
                                >{{ t('applications.subject') }}:</span
                            >
                            {{ draft.content.email.subject }}
                        </p>
                        <DraftMessage
                            :message="draft.content.email"
                            data-test="draft-email"
                        />
                    </section>

                    <JobAdvert
                        :class="{ 'max-lg:hidden': part !== 'job' }"
                        :description="application.job_description"
                    />
                </div>
            </div>

            <DraftFiles
                v-if="!editing"
                class="mt-6"
                :application-id="application.id"
                :version="draft.version"
                :approved="approval?.version === draft.version"
            />

            <ApprovalPanel
                v-if="isLatest && !editing && application.editable && !deciding"
                class="mt-6"
                :application-id="application.id"
                :batch="review?.batch"
                :version="draft.version"
                :approval="approval"
                :working="working"
            />

            <LinkedInPanel
                v-if="linkedin && approval && isLatest && !editing"
                class="mt-6"
                :application-id="application.id"
                :submission="linkedin"
                :version="approval.version"
            />
        </template>

        <section
            v-if="submitted_form?.form && !editing"
            class="mt-6 space-y-3 rounded-xl border p-4 text-sm"
            aria-labelledby="submitted-form"
            data-test="submitted-form"
        >
            <h3 id="submitted-form" class="text-base font-medium">
                {{
                    t(
                        form_sending === null
                            ? 'applications.submitted_form'
                            : 'applications.submitted_form_unknown',
                    )
                }}
            </h3>
            <p class="text-muted-foreground">
                {{
                    t('applications.submitted_at', {
                        time: formatMoment(submitted_form.at),
                    })
                }}
            </p>
            <FormSummary
                :form="submitted_form.form"
                :version="submitted_form.version"
            />
        </section>

        <FollowUpList
            v-if="!editing"
            ref="reminders"
            class="mt-6"
            :title="t('follow_ups.reminders')"
            :items="follow_ups"
            :empty="t('follow_ups.no_reminders')"
            single
        >
            <template #actions>
                <Button
                    variant="outline"
                    size="sm"
                    data-test="add-reminder"
                    @click="addingReminder = true"
                    >{{ t('follow_ups.add') }}</Button
                >
            </template>
        </FollowUpList>
        <ReminderDialog
            v-model:open="addingReminder"
            :application-id="application.id"
            @saved="reminders?.focusHeading()"
        />

        <ApplicationHistory
            v-if="!editing"
            class="mt-6"
            :application="application"
            :history="history"
        />

        <ReviewBar
            v-if="review && !editing"
            :application-id="application.id"
            :review="review"
            :version="deciding ? (draft?.version ?? null) : null"
            :last-change="application.last_change"
            @edit="setEditing(true)"
        />
    </div>
</template>
