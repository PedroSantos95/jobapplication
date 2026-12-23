<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import AccessError from '@/components/AccessError.vue';
import GoogleButton from '@/components/GoogleButton.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/password/confirm';
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import { t } from '@/lib/i18n';

defineOptions({
    layout: {
        title: t('confirm_password.title'),
        description: t('confirm_password.description'),
    },
});
</script>

<template>
    <Head :title="t('confirm_password.title')" />

    <PasskeyVerify
        :routes="{
            options: confirmOptions(),
            submit: confirmStore(),
        }"
        :label="t('confirm_password.passkey')"
        :loading-label="t('confirm_password.passkey_loading')"
        :separator="t('confirm_password.separator')"
    />

    <AccessError />

    <div v-if="!$page.props.auth.hasPassword" class="space-y-6 text-center">
        <p class="text-sm text-muted-foreground">
            {{ t('confirm_password.google_only') }}
        </p>
        <GoogleButton :label="t('google.confirm')" />
    </div>

    <Form
        v-else
        v-bind="store.form()"
        reset-on-success
        v-slot="{ errors, processing }"
    >
        <div class="space-y-6">
            <div class="grid gap-2">
                <Label for="password">{{ t('field.password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="current-password"
                    autofocus
                />

                <InputError :message="errors.password" />
            </div>

            <div class="flex items-center">
                <Button
                    class="w-full"
                    :disabled="processing"
                    data-test="confirm-password-button"
                >
                    <Spinner v-if="processing" />
                    {{ t('common.confirm') }}
                </Button>
            </div>
        </div>
    </Form>
</template>
