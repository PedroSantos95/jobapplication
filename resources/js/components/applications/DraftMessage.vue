<script setup lang="ts">
import { paragraphText } from '@/lib/applications';
import type { DraftMessage } from '@/lib/applications';

defineProps<{ message: DraftMessage }>();
</script>

<template>
    <div class="space-y-4 text-sm leading-relaxed">
        <p>{{ message.greeting }}</p>
        <p v-for="(paragraph, index) in message.paragraphs" :key="index">
            {{ paragraphText(paragraph) }}
        </p>
        <p>
            {{ message.closing }}<br />
            {{ message.signature }}
        </p>
    </div>
</template>
