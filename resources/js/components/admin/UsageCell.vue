<script setup lang="ts">
import { Check, TriangleAlert } from '@lucide/vue';
import type { UsageDay } from '@/components/admin/types';

// The Pixelforge cell of a day: the state in words, then Pixelforge's figures.
// While the comparison loads or after it failed, the cell says so.
defineProps<{
    day: UsageDay | undefined;
    state: 'loading' | 'failed' | 'loaded';
}>();
</script>

<template>
    <td class="px-3 py-2 whitespace-nowrap">
        <span v-if="state === 'loading'" class="text-muted-foreground">
            Loading…
        </span>
        <span
            v-else-if="state === 'failed' || !day"
            class="text-muted-foreground"
        >
            Not loaded
        </span>
        <template v-else>
            <span
                v-if="day.matches"
                class="inline-flex items-center gap-1 font-medium text-green-700 dark:text-green-400"
            >
                <Check class="size-4" aria-hidden="true" />
                Matches
            </span>
            <span
                v-else
                class="inline-flex items-center gap-1 font-medium text-amber-800 dark:text-amber-300"
            >
                <TriangleAlert class="size-4" aria-hidden="true" />
                Differs
            </span>
            <span
                class="block font-mono text-xs text-muted-foreground tabular-nums"
            >
                {{ day.theirs.generations }} · {{ day.theirs.cost }}
            </span>
        </template>
    </td>
</template>
