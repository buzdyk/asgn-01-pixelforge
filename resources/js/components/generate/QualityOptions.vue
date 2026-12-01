<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import type { GenerationQuality } from './types';

defineProps<{
    error?: string;
}>();

const quality = defineModel<GenerationQuality>({ required: true });

const options: { value: GenerationQuality; label: string }[] = [
    { value: 'low', label: 'Low' },
    { value: 'medium', label: 'Medium' },
    { value: 'high', label: 'High' },
];
</script>

<template>
    <fieldset class="grid gap-2" aria-describedby="quality-error">
        <legend class="mb-2 text-sm leading-none font-medium">Quality</legend>
        <div class="grid grid-cols-3 gap-2 sm:gap-3">
            <label
                v-for="option in options"
                :key="option.value"
                class="flex cursor-pointer items-center justify-center gap-1.5 rounded-md border border-input px-2 py-2 text-sm font-medium shadow-xs transition-[color,box-shadow] has-checked:border-primary has-checked:bg-accent has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
            >
                <input
                    v-model="quality"
                    type="radio"
                    name="quality"
                    :value="option.value"
                    :aria-invalid="error ? true : undefined"
                    aria-describedby="quality-error"
                    class="size-4 accent-primary focus-visible:outline-none"
                />
                {{ option.label }}
            </label>
        </div>
        <InputError id="quality-error" :message="error" />
    </fieldset>
</template>
