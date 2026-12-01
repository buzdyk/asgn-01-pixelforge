<script setup lang="ts">
import { computed } from 'vue';
import AmountCells from '@/components/admin/AmountCells.vue';
import AmountHeads from '@/components/admin/AmountHeads.vue';
import ReportTable from '@/components/admin/ReportTable.vue';
import type {
    ReportAmounts,
    ReportDay,
    UsageComparison,
    UsageDay,
} from '@/components/admin/types';
import UsageCell from '@/components/admin/UsageCell.vue';
import UsageDiff from '@/components/admin/UsageDiff.vue';

const props = defineProps<{
    days: ReportDay[];
    totals: ReportAmounts;
    // Pixelforge's usage of the same days: undefined while it loads.
    comparison: UsageComparison | undefined;
    reloading: boolean;
}>();

const state = computed<'loading' | 'failed' | 'loaded'>(() => {
    if (props.comparison === undefined || props.reloading) {
        return 'loading';
    }

    return 'error' in props.comparison ? 'failed' : 'loaded';
});

const usageByDate = computed(
    () =>
        new Map<string, UsageDay>(
            props.comparison && 'days' in props.comparison
                ? props.comparison.days.map((day) => [day.date, day])
                : [],
        ),
);

// Only the days of the table: a late answer for another range can hold other days.
const matching = computed(
    () =>
        props.days.filter((day) => usageByDate.value.get(day.date)?.matches)
            .length,
);

// A day differs only once the comparison is loaded.
function differs(date: string): UsageDay | undefined {
    const day = usageByDate.value.get(date);

    return state.value === 'loaded' && day && !day.matches ? day : undefined;
}
</script>

<template>
    <ReportTable
        caption="Charges per UTC day, compared with Pixelforge's usage"
    >
        <template #head>
            <tr>
                <th scope="col" class="px-3 py-2 font-medium">Day (UTC)</th>
                <th scope="col" class="px-3 py-2 font-medium">Pixelforge</th>
                <AmountHeads />
            </tr>
        </template>
        <template v-for="day in days" :key="day.date">
            <tr
                :class="
                    differs(day.date)
                        ? 'bg-amber-50 dark:bg-amber-950/40'
                        : undefined
                "
            >
                <th
                    scope="row"
                    class="px-3 py-2 text-left font-mono font-normal whitespace-nowrap"
                >
                    {{ day.date }}
                </th>
                <UsageCell :day="usageByDate.get(day.date)" :state="state" />
                <AmountCells :amounts="day" />
            </tr>
            <tr
                v-if="differs(day.date)"
                class="border-t-0 bg-amber-50 dark:bg-amber-950/40"
            >
                <td :colspan="6" class="p-0">
                    <UsageDiff :day="differs(day.date)!" />
                </td>
            </tr>
        </template>
        <template #foot>
            <tr>
                <th scope="row" class="px-3 py-2 text-left">Total</th>
                <td class="px-3 py-2 font-normal whitespace-nowrap">
                    <template v-if="state === 'loaded'">
                        {{ matching }} of {{ days.length }} days match
                    </template>
                </td>
                <AmountCells :amounts="totals" />
            </tr>
        </template>
    </ReportTable>
</template>
