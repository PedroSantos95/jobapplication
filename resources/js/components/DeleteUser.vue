<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import AccountDeletionController from '@/actions/App/Http/Controllers/Settings/AccountDeletionController';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';

const word = t('delete_account.word');
</script>

<template>
    <Form
        v-bind="AccountDeletionController.destroy.form()"
        :options="{ preserveScroll: true }"
        :reset-on-error="['password']"
        class="space-y-4"
        v-slot="{ errors, processing }"
    >
        <div class="grid gap-2">
            <Label for="confirmation">{{
                t('delete_account.word_label', { word })
            }}</Label>
            <Input
                id="confirmation"
                name="confirmation"
                required
                autocomplete="off"
                autocapitalize="characters"
                spellcheck="false"
            />
            <InputError :message="errors.confirmation" />
        </div>

        <div v-if="$page.props.auth.hasPassword" class="grid gap-2">
            <Label for="password">{{
                t('delete_account.password_label')
            }}</Label>
            <PasswordInput
                id="password"
                name="password"
                required
                autocomplete="current-password"
            />
            <InputError :message="errors.password" />
        </div>

        <Button
            type="submit"
            variant="destructive"
            :disabled="processing"
            data-test="confirm-delete-user-button"
            >{{ t('delete_account.submit') }}</Button
        >
    </Form>
</template>
