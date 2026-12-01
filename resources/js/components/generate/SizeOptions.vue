<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import type { GenerationSize } from './types';

defineProps<{
    error?: string;
}>();

const size = defineModel<GenerationSize>({ required: true });

const options: {
    value: GenerationSize;
    label: string;
    dimensions: string;
    shape: string;
}[] = [
    {
        value: '1024x1024',
        label: 'Square',
        dimensions: '1024×1024',
        shape: 'aspect-square',
    },
    {
        value: '1536x1024',
        label: 'Landscape',
        dimensions: '1536×1024',
        shape: 'aspect-[3/2]',
    },
    {
        value: '1024x1536',
        label: 'Portrait',
        dimensions: '1024×1536',
        shape: 'aspect-[2/3]',
    },
];
</script>

<template>
    <fieldset class="grid gap-2" aria-describedby="size-error">
        <legend class="mb-2 text-sm leading-none font-medium">Size</legend>
        <div class="grid grid-cols-3 gap-2 sm:gap-3">
            <label
                v-for="option in options"
                :key="option.value"
                class="flex cursor-pointer flex-col items-center gap-2 rounded-md border border-input p-2 text-center shadow-xs transition-[color,box-shadow] has-checked:border-primary has-checked:bg-accent has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50 sm:p-3"
            >
                <span class="flex h-12 items-center" aria-hidden="true">
                    <span
                        :class="[
                            'block h-full rounded-sm border-2 border-current bg-muted text-muted-foreground',
                            option.shape,
                        ]"
                    />
                </span>
                <span class="flex items-center gap-1.5 text-sm font-medium">
                    <input
                        v-model="size"
                        type="radio"
                        name="size"
                        :value="option.value"
                        :aria-invalid="error ? true : undefined"
                        aria-describedby="size-error"
                        class="size-4 accent-primary focus-visible:outline-none"
                    />
                    {{ option.label }}
                </span>
                <span class="text-xs text-muted-foreground tabular-nums">
                    {{ option.dimensions }}
                </span>
            </label>
        </div>
        <InputError id="size-error" :message="error" />
    </fieldset>
</template>
