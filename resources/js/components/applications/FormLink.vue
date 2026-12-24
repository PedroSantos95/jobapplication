<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { CircleAlert, ExternalLink } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { kit, kitLink } from '@/routes/applications';

const props = defineProps<{ applicationId: number; url: string | null }>();

const changing = ref(false);
const form = useForm({ url: '' });

function save(): void {
    form.put(kitLink(props.applicationId).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            changing.value = false;
            form.reset();
        },
    });
}

/** The link itself opens the tab. From then on this page asks if it was sent. */
function opened(): void {
    router.visit(kit(props.applicationId, { query: { opened: 1 } }), {
        replace: true,
        preserveScroll: true,
        preserveState: true,
    });
}
</script>

<template>
    <section
        class="space-y-4 rounded-xl border p-4 text-sm"
        aria-labelledby="kit-form"
        data-test="form-link"
    >
        <h3 id="kit-form" class="text-base font-medium">
            {{ t('kit.form') }}
        </h3>

        <template v-if="url">
            <p class="text-muted-foreground">{{ url }}</p>
            <div class="flex flex-wrap gap-2">
                <Button as-child>
                    <a
                        :href="url"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="open-form"
                        @click="opened"
                    >
                        <ExternalLink />
                        {{ t('kit.open') }}
                    </a>
                </Button>
                <Button
                    v-if="!changing"
                    variant="outline"
                    data-test="change-link"
                    @click="changing = true"
                    >{{ t('kit.change_link') }}</Button
                >
            </div>
        </template>
        <Alert v-else data-test="no-link">
            <CircleAlert />
            <AlertTitle class="line-clamp-none">{{
                t('kit.no_link_title')
            }}</AlertTitle>
            <AlertDescription>{{ t('kit.no_link') }}</AlertDescription>
        </Alert>

        <form
            v-if="changing || !url"
            class="grid gap-2"
            novalidate
            @submit.prevent="save"
        >
            <Label for="form-url">{{ t('kit.link') }}</Label>
            <Input
                id="form-url"
                v-model="form.url"
                inputmode="url"
                autocomplete="off"
                maxlength="2048"
                :aria-invalid="Boolean(form.errors.url)"
                aria-describedby="form-url-error form-url-help"
            />
            <InputError
                id="form-url-error"
                role="alert"
                :message="form.errors.url"
            />
            <p id="form-url-help" class="text-muted-foreground">
                {{ t('kit.link_help') }}
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing || form.url.trim() === ''"
                    >{{ t('kit.save_link') }}</Button
                >
                <Button
                    v-if="url"
                    type="button"
                    variant="outline"
                    @click="changing = false"
                    >{{ t('common.cancel') }}</Button
                >
            </div>
        </form>
    </section>
</template>
