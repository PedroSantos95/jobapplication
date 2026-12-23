<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useMainNavigation } from '@/composables/useMainNavigation';
import { t } from '@/lib/i18n';

const navigation = useMainNavigation();
const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <nav
        class="fixed inset-x-0 bottom-0 z-10 flex h-16 border-t bg-background md:hidden"
        :aria-label="t('common.menu')"
        data-test="bottom-nav"
    >
        <Link
            v-for="item in navigation"
            :key="item.title"
            :href="item.href"
            :aria-current="isCurrentOrParentUrl(item.href) ? 'page' : undefined"
            class="flex flex-auto flex-col items-center justify-center gap-1 text-[0.6875rem] text-muted-foreground focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset aria-[current=page]:font-semibold aria-[current=page]:text-foreground"
        >
            <component :is="item.icon" class="size-5" />
            {{ item.title }}
        </Link>
    </nav>
</template>
