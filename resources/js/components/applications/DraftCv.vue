<script setup lang="ts">
import { computed } from 'vue';
import type { DraftContent } from '@/lib/applications';
import { factDetails, formatPeriod, toFormValue } from '@/lib/careerFacts';
import type { CareerFactKind } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

const props = defineProps<{ cv: DraftContent['cv'] }>();

const contact = computed(() =>
    [
        props.cv.contact.email,
        props.cv.contact.phone,
        props.cv.contact.location,
        ...props.cv.links.map((link) => link.url),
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
            entries: props.cv[name].map((entry) => ({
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
            text: props.cv.skills
                .map((skill) => toFormValue(skill.name))
                .join(' · '),
        },
        { name: 'languages' as const, text: details('language') },
        { name: 'certifications' as const, text: details('certification') },
    ].filter((list) => list.text !== ''),
);

function details(kind: Extract<CareerFactKind, 'language' | 'certification'>) {
    return props.cv[`${kind}s`]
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

        <p>{{ cv.summary.map((line) => line.text).join(' ') }}</p>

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
                        {{ line.text }}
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
    </div>
</template>
