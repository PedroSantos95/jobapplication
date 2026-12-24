<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CircleCheck, Clock, Pencil, Trash2 } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { Review } from '@/lib/batches';
import { t } from '@/lib/i18n';
import { approve } from '@/routes/applications';
import { discard, later, review as goOn, show } from '@/routes/batches';

/** The decisions about one application of a batch. Each opens the next. */
const props = defineProps<{
    applicationId: number;
    review: Review;
    /** The version on the screen, when it can be decided about. */
    version: number | null;
    lastChange: number | null;
}>();
const emit = defineEmits<{ edit: [] }>();

const processing = ref(false);
const status = ref<HTMLElement>();

// Another application took the place of the last one, so the keyboard starts
// here. The page is at its top and stays there.
onMounted(() => status.value?.focus({ preventScroll: true }));

function send(url: string, data: Record<string, number | null> = {}): void {
    router.post(url, data, {
        // The next application starts with a fresh page.
        preserveState: 'errors',
        preserveScroll: 'errors',
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
    });
}
</script>

<template>
    <!-- Above the navigation bar of a phone. -->
    <section
        class="sticky bottom-16 z-5 mt-6 border-t bg-background py-3 md:bottom-0"
        :aria-label="t('batches.review_label')"
        data-test="review-bar"
    >
        <p
            ref="status"
            tabindex="-1"
            class="mb-2 text-sm outline-none"
            data-test="remaining"
        >
            {{
                review.remaining === 1
                    ? t('batches.remaining_one')
                    : t('batches.remaining', { count: review.remaining })
            }}
            <Link
                :href="show(review.batch)"
                class="ml-1 underline underline-offset-4"
                >{{ t('batches.leave_review') }}</Link
            >
        </p>
        <div
            v-if="version !== null"
            class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap"
        >
            <Button
                :disabled="processing"
                data-test="review-approve"
                @click="
                    send(approve(props.applicationId).url, {
                        version,
                        batch: review.batch,
                    })
                "
            >
                <CircleCheck />
                {{ t('batches.approve') }}
            </Button>
            <Button
                variant="outline"
                :disabled="processing"
                data-test="review-edit"
                @click="emit('edit')"
            >
                <Pencil />
                {{ t('applications.edit') }}
            </Button>
            <Button
                variant="outline"
                :disabled="processing"
                data-test="review-later"
                @click="
                    send(later(review.batch).url, {
                        application: props.applicationId,
                    })
                "
            >
                <Clock />
                {{ t('batches.later') }}
            </Button>
            <Button
                variant="outline"
                :disabled="processing"
                data-test="review-discard"
                @click="
                    send(discard(review.batch).url, {
                        application: props.applicationId,
                        seen: lastChange,
                    })
                "
            >
                <Trash2 />
                {{ t('batches.discard') }}
            </Button>
        </div>
        <Button
            v-else-if="review.remaining > 0"
            :disabled="processing"
            data-test="review-next"
            @click="send(goOn(review.batch).url)"
            >{{ t('batches.next') }}</Button
        >
    </section>
</template>
