<script setup lang="ts">
import { Head, Link, useRemember } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { Ref } from 'vue';
import StatusDialog from '@/components/applications/StatusDialog.vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import EmptyPage from '@/components/EmptyPage.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { boardColumns } from '@/lib/applications';
import type { ApplicationSummary } from '@/lib/applications';
import { countsText } from '@/lib/batches';
import type { BatchSummary } from '@/lib/batches';
import { dayOf, formatDay, formatMoment } from '@/lib/dates';
import { t } from '@/lib/i18n';
import { index, show } from '@/routes/applications';
import { show as showBatch } from '@/routes/batches';

const props = defineProps<{
    applications: ApplicationSummary[];
    /** Those that still go on or need the person. */
    batches: BatchSummary[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: t('nav.applications'), href: index() }],
    },
});

const columns = computed(() => boardColumns(props.applications));

/** Only on a phone, where the board is a list. */
const everything = 'all';
const filter = useRemember(
    ref(everything),
    'applications-filter',
) as Ref<string>;
const filters = computed(() => [
    {
        value: everything,
        label: t('applications.filter_all', {
            count: props.applications.length,
        }),
    },
    ...columns.value.map((column) => ({
        value: column.state as string,
        label: t('applications.filter_option', {
            state: t(`applications.state.${column.state}`),
            count: column.applications.length,
        }),
    })),
]);

function hiddenOnPhone(column: (typeof columns.value)[number]): boolean {
    return filter.value === everything
        ? column.applications.length === 0
        : filter.value !== column.state;
}

const changing = ref(false);
const chosenId = ref<number>();
const chosen = computed(() =>
    props.applications.find((item) => item.id === chosenId.value),
);

function change(application: ApplicationSummary): void {
    chosenId.value = application.id;
    changing.value = true;
}

/** The card is in another column, or hidden by the filter of the phone. */
function focusChosen(): void {
    const card = document.querySelector<HTMLElement>(
        `[data-application="${chosenId.value}"] a`,
    );
    (card?.offsetParent
        ? card
        : document.getElementById('applications-filter')
    )?.focus();
}
</script>

<template>
    <Head :title="t('nav.applications')" />

    <EmptyPage
        v-if="applications.length === 0"
        :title="t('nav.applications')"
        :empty-title="t('applications.empty_title')"
        :empty-description="t('applications.empty_description')"
        :icon="ClipboardList"
    />

    <div v-else class="w-full min-w-0 px-4 py-6">
        <Heading :title="t('nav.applications')" />

        <StatusDialog
            v-if="chosen"
            v-model:open="changing"
            :application="chosen"
            @opener-gone="focusChosen"
        />

        <section
            v-if="batches.length > 0"
            class="mb-6 max-w-3xl"
            aria-labelledby="batches"
            data-test="batches"
        >
            <h3 id="batches" class="mb-2 text-sm font-medium">
                {{ t('batches.unfinished') }}
            </h3>
            <ul class="divide-y rounded-xl border">
                <li
                    v-for="batch in batches"
                    :key="batch.id"
                    class="relative p-3 text-sm hover:bg-accent/50"
                >
                    <Link
                        :href="showBatch(batch.id)"
                        class="font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                        >{{
                            t('batches.name', {
                                time: formatMoment(batch.created_at),
                            })
                        }}</Link
                    >
                    <p class="text-muted-foreground">
                        {{ countsText(batch.counts) }}
                    </p>
                </li>
            </ul>
        </section>

        <div class="mb-6 grid gap-2 md:hidden">
            <Label for="applications-filter">{{
                t('applications.filter')
            }}</Label>
            <OptionSelect
                id="applications-filter"
                v-model="filter"
                :options="filters"
            />
        </div>

        <!-- It can be focused, so the arrow keys scroll it. -->
        <div
            class="flex flex-col gap-6 rounded-xl outline-none focus-visible:ring-[3px] focus-visible:ring-ring md:flex-row md:items-start md:gap-3 md:overflow-x-auto md:pb-4"
            role="region"
            tabindex="0"
            :aria-label="t('applications.board')"
            data-test="board"
        >
            <section
                v-for="column in columns"
                :key="column.state"
                class="md:w-60 md:shrink-0 md:rounded-xl md:bg-muted/50 md:p-2"
                :class="{ 'max-md:hidden': hiddenOnPhone(column) }"
                :aria-labelledby="`column-${column.state}`"
                :data-test="`column-${column.state}`"
            >
                <h3
                    :id="`column-${column.state}`"
                    class="mb-2 flex items-center gap-2 text-sm font-medium md:px-2 md:py-1"
                >
                    {{ t(`applications.state.${column.state}`) }}
                    <Badge variant="secondary">{{
                        column.applications.length
                    }}</Badge>
                </h3>
                <p
                    v-if="column.applications.length === 0"
                    class="text-sm text-muted-foreground md:px-2 md:pb-1"
                >
                    {{ t('applications.column_empty') }}
                </p>
                <ul v-else class="space-y-2">
                    <li
                        v-for="application in column.applications"
                        :key="application.id"
                        class="relative rounded-lg border bg-background p-3 wrap-anywhere hover:bg-accent/50"
                        :data-application="application.id"
                        data-test="application"
                    >
                        <Link
                            :href="show(application.id)"
                            class="font-medium outline-none after:absolute after:inset-0 after:rounded-lg focus-visible:after:ring-[3px] focus-visible:after:ring-ring focus-visible:after:ring-inset"
                            >{{ application.job_title }}</Link
                        >
                        <p class="text-sm">{{ application.job_company }}</p>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{
                                application.interview_at
                                    ? t('applications.interview_on', {
                                          time: formatMoment(
                                              application.interview_at,
                                          ),
                                      })
                                    : formatDay(
                                          dayOf(
                                              application.since ??
                                                  application.created_at,
                                          ),
                                      )
                            }}
                        </p>
                        <Button
                            v-if="application.next_states.length > 0"
                            variant="outline"
                            size="sm"
                            class="relative z-10 mt-2"
                            :aria-label="
                                t('applications.status.change_label', {
                                    name: application.job_title,
                                })
                            "
                            @click="change(application)"
                            >{{ t('applications.status.change') }}</Button
                        >
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
