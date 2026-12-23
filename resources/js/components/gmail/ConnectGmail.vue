<script setup lang="ts">
import { Mail } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import type { GmailStatus } from '@/lib/gmail';
import { t } from '@/lib/i18n';
import { connect } from '@/routes/gmail';

defineProps<{
    status: Exclude<GmailStatus, 'ready'>;
    /** To come back to the email of this application. */
    applicationId?: number;
}>();
</script>

<template>
    <div class="space-y-3 text-sm" data-test="connect-gmail">
        <p v-if="status === 'unavailable'">{{ t('gmail.unavailable') }}</p>
        <template v-else>
            <p v-if="status === 'lost'" class="font-medium" role="alert">
                {{ t('gmail.lost') }}
            </p>
            <p>{{ t('gmail.permission') }}</p>
            <!-- A plain link, because the next page is on Google's site. -->
            <Button as-child>
                <a
                    :href="
                        connect.url(
                            applicationId === undefined
                                ? {}
                                : { query: { application: applicationId } },
                        )
                    "
                >
                    <Mail />
                    {{
                        status === 'lost'
                            ? t('gmail.reconnect')
                            : t('gmail.connect')
                    }}
                </a>
            </Button>
        </template>
    </div>
</template>
