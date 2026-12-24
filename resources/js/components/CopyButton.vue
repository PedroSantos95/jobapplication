<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { useClipboard } from '@vueuse/core';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

defineProps<{
    text: string;
    /** What it copies, for who cannot see what is beside it. */
    name: string;
}>();

// `legacy` also works where the browser has no clipboard, such as a phone
// that opens the app without https.
const { copy, copied } = useClipboard({ legacy: true });
</script>

<template>
    <Button
        type="button"
        variant="outline"
        size="sm"
        class="shrink-0"
        :aria-label="t('kit.copy_named', { name })"
        data-test="copy"
        @click="copy(text)"
    >
        <Check v-if="copied" />
        <Copy v-else />
        {{ copied ? t('kit.copied') : t('common.copy') }}
    </Button>
    <span class="sr-only" role="status">{{
        copied ? t('kit.copied_named', { name }) : ''
    }}</span>
</template>
