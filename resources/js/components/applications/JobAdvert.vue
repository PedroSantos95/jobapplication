<script setup lang="ts">
import { t } from '@/lib/i18n';

/** The advert as it was when the application was created. */
defineProps<{ description: string }>();
</script>

<template>
    <section class="rounded-xl border p-4" aria-labelledby="application-job">
        <h3 id="application-job" class="mb-4 text-base font-medium">
            {{ t('applications.part.job') }}
        </h3>
        <!-- Untrusted text: only ever shown escaped. -->
        <p
            class="text-sm leading-relaxed whitespace-pre-line"
            data-test="job-description"
        >
            {{ description }}
        </p>
    </section>
</template>
