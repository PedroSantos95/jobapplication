<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { screenParts } from '@/lib/applications';
import type { ScreenPart } from '@/lib/applications';
import { t } from '@/lib/i18n';

/** On a phone one part shows at a time. On a wide screen they all do. */
const active = defineModel<ScreenPart>({ required: true });
</script>

<template>
    <div
        role="group"
        :aria-label="t('applications.parts')"
        class="mb-4 grid grid-cols-4 gap-1 rounded-lg bg-muted p-1 lg:hidden"
    >
        <Button
            v-for="part in screenParts"
            :key="part"
            type="button"
            size="sm"
            :variant="active === part ? 'outline' : 'ghost'"
            class="px-1"
            :aria-pressed="active === part"
            @click="active = part"
        >
            {{ t(`applications.part.${part}`) }}
        </Button>
    </div>
</template>
