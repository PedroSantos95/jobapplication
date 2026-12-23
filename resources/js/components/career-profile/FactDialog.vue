<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/CareerFactController';
import MonthInput from '@/components/career-profile/MonthInput.vue';
import OptionSelect from '@/components/career-profile/OptionSelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    DialogDescription,
    Dialog,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { factFields, toFormValue, toPayload } from '@/lib/careerFacts';
import type { CareerFact, CareerFactKind } from '@/lib/careerFacts';
import { t } from '@/lib/i18n';

const props = defineProps<{
    kind: CareerFactKind;
    /** The fact to change. Without one, a new fact is added. */
    fact?: Pick<CareerFact, 'data'> & { id: string };
    /** Where a change goes, when it is not the profile itself. */
    updateUrl?: string;
    parentId?: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const page = usePage();
const values = ref<Record<string, string>>({});
const errors = ref<Record<string, string>>({});
const processing = ref(false);

const fields = computed(() => factFields[props.kind]);

watch(
    open,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        const { name, email } = page.props.auth.user;
        const initial: CareerFact['data'] =
            props.fact?.data ??
            (props.kind === 'contact' ? { name, email } : {});

        values.value = Object.fromEntries(
            fields.value.map((field) => [
                field.name,
                toFormValue(initial[field.name]),
            ]),
        );
        errors.value = {};
    },
    { immediate: true },
);

/** The first error of a field, or of one of its lines. */
function errorOf(name: string): string | undefined {
    return Object.entries(errors.value).find(
        ([key]) => key === name || key.startsWith(`${name}.`),
    )?.[1];
}

function describedBy(name: string, help?: string): string | undefined {
    if (errorOf(name)) {
        return `fact-${name}-error`;
    }

    return help ? `fact-${name}-help` : undefined;
}

function submit(): void {
    const data = toPayload(props.kind, values.value);
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onError: (received: Record<string, string>) =>
            (errors.value = received),
        onSuccess: () => (open.value = false),
    };

    if (props.fact) {
        router.put(props.updateUrl ?? update(props.fact.id).url, data, options);
    } else {
        router.post(
            store().url,
            {
                ...data,
                kind: props.kind,
                ...(props.parentId ? { parent_id: props.parentId } : {}),
            },
            options,
        );
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <!-- A click outside must not throw away what was typed. -->
        <DialogScrollContent @interact-outside.prevent>
            <DialogHeader>
                <DialogTitle>{{
                    t(`career_profile.item.${kind}`)
                }}</DialogTitle>
                <DialogDescription class="sr-only">{{
                    t('career_profile.description')
                }}</DialogDescription>
            </DialogHeader>

            <form class="grid gap-5" novalidate @submit.prevent="submit">
                <div
                    v-for="field in fields"
                    :key="field.name"
                    class="grid gap-2"
                >
                    <Label :for="`fact-${field.name}`">
                        {{ field.label }}
                        <span
                            v-if="!field.required"
                            class="font-normal text-muted-foreground"
                            >({{ t('career_profile.optional') }})</span
                        >
                    </Label>

                    <Textarea
                        v-if="
                            field.type === 'textarea' || field.type === 'lines'
                        "
                        :id="`fact-${field.name}`"
                        v-model="values[field.name]"
                        class="max-h-80"
                        :rows="field.type === 'lines' ? 2 : 4"
                        :aria-invalid="Boolean(errorOf(field.name))"
                        :aria-describedby="describedBy(field.name, field.help)"
                    />
                    <MonthInput
                        v-else-if="field.type === 'month'"
                        :id="`fact-${field.name}`"
                        v-model="values[field.name]"
                        :label="field.label"
                        :clearable="!field.required"
                        :invalid="Boolean(errorOf(field.name))"
                        :describedby="describedBy(field.name, field.help)"
                    />
                    <OptionSelect
                        v-else-if="field.type === 'select'"
                        :id="`fact-${field.name}`"
                        v-model="values[field.name]"
                        :options="field.options ?? []"
                        :clearable="!field.required"
                        :aria-invalid="Boolean(errorOf(field.name))"
                        :aria-describedby="describedBy(field.name, field.help)"
                    />
                    <Input
                        v-else
                        :id="`fact-${field.name}`"
                        v-model="values[field.name]"
                        :type="field.type === 'number' ? 'text' : field.type"
                        :inputmode="
                            field.type === 'number' ? 'numeric' : undefined
                        "
                        :autocomplete="field.autocomplete ?? 'off'"
                        :aria-invalid="Boolean(errorOf(field.name))"
                        :aria-describedby="describedBy(field.name, field.help)"
                    />

                    <InputError
                        :id="`fact-${field.name}-error`"
                        :message="errorOf(field.name)"
                    />
                    <p
                        v-if="field.help && !errorOf(field.name)"
                        :id="`fact-${field.name}-help`"
                        class="text-xs text-muted-foreground"
                    >
                        {{ field.help }}
                    </p>
                </div>

                <InputError :message="errors.kind ?? errors.parent_id" />

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        @click="open = false"
                        >{{ t('common.cancel') }}</Button
                    >
                    <Button type="submit" :disabled="processing">{{
                        t('common.save')
                    }}</Button>
                </DialogFooter>
            </form>
        </DialogScrollContent>
    </Dialog>
</template>
