<script setup lang="ts">
import { computed, ref } from 'vue';
import SourcedLine from '@/components/applications/SourcedLine.vue';
import { Button } from '@/components/ui/button';
import { factText, leftOutFacts } from '@/lib/applications';
import type { Draft } from '@/lib/applications';
import { factDetails, formatPeriod, toFormValue } from '@/lib/careerFacts';
import type { CareerFactKind } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

const props = defineProps<{ draft: Pick<Draft, 'content' | 'facts'> }>();

const cv = computed(() => props.draft.content.cv);
const showFacts = ref(false);
const leftOut = computed(() => leftOutFacts(props.draft));

/** The job of a result, because a result alone does not say where it was. */
function employerOf(parentId: string | null): string {
    return parentId === null
        ? ''
        : toFormValue(props.draft.facts[parentId]?.data.employer);
}

const contact = computed(() =>
    [
        cv.value.contact.email,
        cv.value.contact.phone,
        cv.value.contact.location,
        ...cv.value.links.map((link) => link.url),
    ]
        .map(toFormValue)
        .filter((value) => value !== ''),
);

const sections = computed(() =>
    (
        [
            ['experiences', 'role', 'employer'],
            ['projects', 'name', 'url'],
            ['education', 'qualification', 'institution'],
        ] as const
    )
        .map(([name, title, place]) => ({
            name,
            entries: cv.value[name].map((entry) => ({
                id: entry.fact_id,
                title: toFormValue(entry[title]),
                details: [
                    toFormValue(entry[place]),
                    toFormValue(entry.location),
                    formatPeriod({ data: entry }),
                ]
                    .filter((value) => value !== '')
                    .join(' · '),
                lines: entry.lines,
            })),
        }))
        .filter((section) => section.entries.length > 0),
);

const lists = computed(() =>
    [
        {
            name: 'skills' as const,
            text: cv.value.skills
                .map((skill) => toFormValue(skill.name))
                .join(' · '),
        },
        { name: 'languages' as const, text: details('language') },
        { name: 'certifications' as const, text: details('certification') },
    ].filter((list) => list.text !== ''),
);

function details(kind: Extract<CareerFactKind, 'language' | 'certification'>) {
    return cv.value[`${kind}s`]
        .map((item) => {
            const more = factDetails({ kind, data: item });

            return toFormValue(item.name) + (more === '' ? '' : ` (${more})`);
        })
        .join('\n');
}
</script>

<template>
    <div class="space-y-6 text-sm leading-relaxed">
        <div>
            <p class="text-lg font-semibold">{{ cv.contact.name }}</p>
            <p class="text-muted-foreground">{{ contact.join(' · ') }}</p>
        </div>

        <Button
            variant="outline"
            size="sm"
            :aria-pressed="showFacts"
            @click="showFacts = !showFacts"
        >
            {{
                showFacts
                    ? t('applications.hide_facts')
                    : t('applications.show_facts')
            }}
        </Button>

        <div class="space-y-1">
            <SourcedLine
                v-for="(line, index) in cv.summary"
                :key="index"
                :line="line"
                :facts="draft.facts"
                :open="showFacts"
            />
        </div>

        <div v-for="section in sections" :key="section.name" class="space-y-4">
            <h4 class="border-b pb-1 font-medium">
                {{ t(`applications.cv.${section.name}`) }}
            </h4>
            <div v-for="entry in section.entries" :key="entry.id">
                <p class="font-medium">{{ entry.title }}</p>
                <p class="text-muted-foreground">{{ entry.details }}</p>
                <ul
                    v-if="entry.lines.length > 0"
                    class="mt-1 list-disc space-y-1 pl-5"
                >
                    <li v-for="(line, index) in entry.lines" :key="index">
                        <SourcedLine
                            :line="line"
                            :facts="draft.facts"
                            :open="showFacts"
                        />
                    </li>
                </ul>
            </div>
        </div>

        <div v-for="list in lists" :key="list.name" class="space-y-2">
            <h4 class="border-b pb-1 font-medium">
                {{ t(`applications.cv.${list.name}`) }}
            </h4>
            <p class="whitespace-pre-line">{{ list.text }}</p>
        </div>

        <details
            v-if="leftOut.length > 0"
            class="rounded-lg border border-dashed p-3"
            data-test="left-out"
        >
            <summary class="cursor-pointer font-medium">
                {{ t('applications.left_out') }} ({{ leftOut.length }})
            </summary>
            <ul class="mt-2 list-disc space-y-1 pl-5">
                <li v-for="fact in leftOut" :key="fact.id">
                    <span class="text-muted-foreground"
                        >{{ t(`career_profile.item.${fact.kind}`)
                        }}<template v-if="employerOf(fact.parent_id)">
                            ({{ employerOf(fact.parent_id) }})</template
                        >:</span
                    >
                    {{ factText(fact) }}
                </li>
            </ul>
        </details>
    </div>
</template>
