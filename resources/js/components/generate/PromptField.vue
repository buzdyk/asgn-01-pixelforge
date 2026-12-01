<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { PROMPT_MAX } from './types';

defineProps<{
    error?: string;
}>();

const prompt = defineModel<string>({ required: true });

const numbers = new Intl.NumberFormat('en-US');

// Code points, as the server's max rule counts them (mb_strlen), not UTF-16 units.
const length = computed(() => [...prompt.value].length);
const over = computed(() => length.value - PROMPT_MAX);
</script>

<template>
    <div class="grid gap-2">
        <Label for="prompt">Prompt</Label>
        <textarea
            id="prompt"
            v-model="prompt"
            name="prompt"
            rows="5"
            placeholder="A lighthouse on a cliff at dawn, oil painting"
            :aria-invalid="error ? true : undefined"
            aria-describedby="prompt-counter prompt-error"
            class="min-h-28 w-full min-w-0 resize-y rounded-md border border-input bg-transparent px-3 py-2 text-base break-words shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 md:text-sm dark:bg-input/30 dark:aria-invalid:ring-destructive/40"
        />
        <p
            id="prompt-counter"
            :class="
                cn(
                    'text-sm text-muted-foreground tabular-nums',
                    over > 0 && 'font-medium text-red-600 dark:text-red-500',
                )
            "
        >
            {{ numbers.format(length) }} / {{ numbers.format(PROMPT_MAX) }}
            <span v-if="over > 0">
                · {{ numbers.format(over) }} over the limit
            </span>
        </p>
        <InputError id="prompt-error" :message="error" />
    </div>
</template>
