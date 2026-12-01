<script setup lang="ts">
import type { ReportAmounts } from '@/components/admin/types';

// The amounts print as the server gave them: exact strings, never numbers.
defineProps<{
    amounts: Pick<ReportAmounts, 'charged' | 'providerCost' | 'profit'> & {
        generations?: number;
    };
}>();
</script>

<template>
    <td
        v-if="amounts.generations !== undefined"
        class="px-3 py-2 text-right font-mono whitespace-nowrap tabular-nums"
    >
        {{ amounts.generations }}
    </td>
    <td class="px-3 py-2 text-right font-mono whitespace-nowrap tabular-nums">
        {{ amounts.charged }}
    </td>
    <td class="px-3 py-2 text-right font-mono whitespace-nowrap tabular-nums">
        {{ amounts.providerCost }}
    </td>
    <td class="px-3 py-2 text-right font-mono whitespace-nowrap tabular-nums">
        {{ amounts.profit }}
    </td>
</template>
