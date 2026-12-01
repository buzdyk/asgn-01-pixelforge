<script setup lang="ts">
import AmountCells from '@/components/admin/AmountCells.vue';
import AmountHeads from '@/components/admin/AmountHeads.vue';
import ReportTable from '@/components/admin/ReportTable.vue';
import type { ReportAmounts, ReportDay } from '@/components/admin/types';

defineProps<{
    days: ReportDay[];
    totals: ReportAmounts;
}>();
</script>

<template>
    <ReportTable caption="Charges per UTC day">
        <template #head>
            <tr>
                <th scope="col" class="px-3 py-2 font-medium">Day (UTC)</th>
                <AmountHeads />
            </tr>
        </template>
        <tr v-for="day in days" :key="day.date">
            <th
                scope="row"
                class="px-3 py-2 text-left font-mono font-normal whitespace-nowrap"
            >
                {{ day.date }}
            </th>
            <AmountCells :amounts="day" />
        </tr>
        <template #foot>
            <tr>
                <th scope="row" class="px-3 py-2 text-left">Total</th>
                <AmountCells :amounts="totals" />
            </tr>
        </template>
    </ReportTable>
</template>
