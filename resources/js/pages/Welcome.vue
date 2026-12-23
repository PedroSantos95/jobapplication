<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import GoogleButton from '@/components/GoogleButton.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { login, register } from '@/routes';

defineProps<{
    canUseGoogle: boolean;
}>();
</script>

<template>
    <Head :title="t('welcome.title')" />

    <main
        class="flex min-h-svh flex-col items-center justify-center gap-8 bg-background p-6 text-center"
    >
        <div class="flex items-center gap-3 text-xl font-semibold">
            <AppLogoIcon class="size-9" />
            {{ $page.props.name }}
        </div>

        <div class="max-w-md space-y-3">
            <h1 class="text-3xl font-semibold tracking-tight text-balance">
                {{ t('welcome.title') }}
            </h1>
            <p class="text-muted-foreground">{{ t('welcome.description') }}</p>
        </div>

        <div class="flex w-full max-w-xs flex-col gap-3">
            <GoogleButton v-if="canUseGoogle" />
            <Button as-child>
                <Link :href="register()">{{ t('register.submit') }}</Link>
            </Button>
            <Button variant="outline" as-child>
                <Link :href="login()">{{ t('login.submit') }}</Link>
            </Button>
        </div>
    </main>
</template>
