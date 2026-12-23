<script setup lang="ts">
import { useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

defineProps<{
    label: string;
    error?: string;
    help?: string;
    multiline?: boolean;
}>();

const value = defineModel<string>({ required: true });
const id = useId();
</script>

<template>
    <div class="grid gap-1.5">
        <Label :for="id">{{ label }}</Label>
        <component
            :is="multiline ? Textarea : Input"
            :id="id"
            v-model="value"
            :aria-invalid="Boolean(error)"
            :aria-describedby="
                error ? `${id}-error` : help ? `${id}-help` : undefined
            "
            autocomplete="off"
        />
        <InputError :id="`${id}-error`" :message="error" />
        <p
            v-if="help && !error"
            :id="`${id}-help`"
            class="text-xs text-muted-foreground"
        >
            {{ help }}
        </p>
    </div>
</template>
