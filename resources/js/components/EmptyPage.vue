<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import PlaceholderPattern from '@/components/PlaceholderPattern.vue';

defineProps<{
    title: string;
    description?: string;
    /** Leave both out when the slot says it all. */
    emptyTitle?: string;
    emptyDescription?: string;
    icon: LucideIcon;
}>();
</script>

<template>
    <div class="flex flex-1 flex-col px-4 py-6">
        <Heading :title="title" :description="description" />

        <div
            class="relative flex min-h-72 flex-1 items-center justify-center overflow-hidden rounded-xl border border-sidebar-border/70 p-6 dark:border-sidebar-border"
        >
            <PlaceholderPattern />
            <div
                class="relative max-w-sm rounded-xl bg-background px-6 py-8 text-center"
            >
                <component
                    :is="icon"
                    class="mx-auto mb-4 size-8 text-muted-foreground"
                />
                <p v-if="emptyTitle" class="font-medium">{{ emptyTitle }}</p>
                <p
                    v-if="emptyDescription"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{ emptyDescription }}
                </p>
                <slot />
            </div>
        </div>
    </div>
</template>
