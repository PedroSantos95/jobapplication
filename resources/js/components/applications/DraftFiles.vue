<script setup lang="ts">
import { Download, FileText } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { file } from '@/routes/applications';

const props = defineProps<{
    applicationId: number;
    version: number;
    approved: boolean;
}>();

function address(document: 'cv' | 'letter', download = false): string {
    return file(
        { application: props.applicationId, version: props.version, document },
        download ? { query: { download: 1 } } : {},
    ).url;
}
</script>

<template>
    <section
        class="rounded-xl border p-4 text-sm"
        aria-labelledby="draft-files"
        data-test="files"
    >
        <h3 id="draft-files" class="mb-2 text-base font-medium">
            {{ t('applications.files') }}
        </h3>
        <p class="mb-4 text-muted-foreground">
            {{
                approved
                    ? t('applications.files_approved')
                    : t('applications.files_preview')
            }}
        </p>
        <ul class="space-y-3">
            <li
                v-for="document in ['cv', 'letter'] as const"
                :key="document"
                class="flex flex-wrap items-center gap-2"
            >
                <span class="w-20 font-medium">{{
                    t(`applications.part.${document}`)
                }}</span>
                <Button variant="outline" size="sm" as-child>
                    <a
                        :href="address(document)"
                        target="_blank"
                        rel="noopener"
                        :aria-label="
                            t('applications.file_open_label', {
                                name: t(`applications.part.${document}`),
                            })
                        "
                    >
                        <FileText />
                        {{ t('applications.file_open') }}
                    </a>
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <a
                        :href="address(document, true)"
                        download
                        :aria-label="
                            t('applications.file_download_label', {
                                name: t(`applications.part.${document}`),
                            })
                        "
                    >
                        <Download />
                        {{ t('applications.file_download') }}
                    </a>
                </Button>
            </li>
        </ul>
    </section>
</template>
