<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AlertError from '@/components/AlertError.vue';
import { t } from '@/lib/i18n';

/** Why the server refused to let this person in, if it did. */
const page = usePage();
const message = computed(() => page.props.errors.access);
</script>

<template>
    <AlertError v-if="message" :title="t('access.title')" :errors="[message]" />
</template>
