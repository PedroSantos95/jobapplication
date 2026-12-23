<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { useClipboard } from '@vueuse/core';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

defineProps<{ command: string }>();

const { copy, copied, isSupported } = useClipboard();
</script>

<template>
    <div class="flex items-center gap-2 rounded-md bg-muted px-3 py-2">
        <code class="min-w-0 flex-1 text-sm wrap-anywhere">{{ command }}</code>
        <Button
            v-if="isSupported"
            variant="ghost"
            size="icon"
            :aria-label="copied ? t('helpers.copied') : t('common.copy')"
            @click="copy(command)"
        >
            <Check v-if="copied" />
            <Copy v-else />
        </Button>
    </div>
</template>
