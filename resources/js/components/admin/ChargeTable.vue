<script setup lang="ts">
import AmountCells from '@/components/admin/AmountCells.vue';
import AmountHeads from '@/components/admin/AmountHeads.vue';
import ReportTable from '@/components/admin/ReportTable.vue';
import type { ReportAmounts, ReportCharge } from '@/components/admin/types';

defineProps<{
    charges: ReportCharge[];
    totals: ReportAmounts;
}>();
</script>

<template>
    <p
        v-if="charges.length === 0"
        class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
    >
        No generation of this user was charged in this range. Pick a wider range
        on the report to see older charges.
    </p>
    <ReportTable v-else caption="Charged generations of the user">
        <template #head>
            <tr>
                <th scope="col" class="px-3 py-2 font-medium">
                    Completed (UTC)
                </th>
                <th scope="col" class="px-3 py-2 font-medium">Generation</th>
                <AmountHeads :generations="false" />
            </tr>
        </template>
        <tr v-for="charge in charges" :key="charge.generationId">
            <td class="px-3 py-2 font-mono whitespace-nowrap">
                {{ charge.completedAt }}
            </td>
            <td class="max-w-xs min-w-48 px-3 py-2">
                <p class="line-clamp-2 break-words" :title="charge.prompt">
                    {{ charge.prompt }}
                </p>
                <span class="block text-muted-foreground">
                    {{ charge.size }} · {{ charge.quality }} ·
                    <span class="font-mono">{{ charge.generationId }}</span>
                </span>
            </td>
            <AmountCells :amounts="charge" />
        </tr>
        <template #foot>
            <tr>
                <th scope="row" colspan="2" class="px-3 py-2 text-left">
                    Total of the range ({{ totals.generations }}
                    {{
                        totals.generations === 1 ? 'generation' : 'generations'
                    }})
                </th>
                <AmountCells
                    :amounts="{
                        charged: totals.charged,
                        providerCost: totals.providerCost,
                        profit: totals.profit,
                    }"
                />
            </tr>
        </template>
    </ReportTable>
</template>
