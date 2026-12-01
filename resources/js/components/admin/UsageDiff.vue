<script setup lang="ts">
import type { UsageDay } from '@/components/admin/types';

// The detail of a day that differs: ours, Pixelforge's and the signed
// difference, of the count and of the cost. It stays in view on a narrow
// screen while the table scrolls sideways.
defineProps<{
    day: UsageDay;
}>();

/** A positive count difference gets its sign; the cost has its own from the server. */
function signed(value: number): string {
    return value > 0 ? `+${value}` : String(value);
}
</script>

<template>
    <div
        class="sticky left-0 w-[calc(100vw-3rem)] max-w-md px-3 py-2 text-xs sm:w-auto"
    >
        <table class="w-full">
            <caption class="sr-only">
                Ours and Pixelforge's usage on
                {{ day.date }}
            </caption>
            <thead>
                <tr class="text-muted-foreground">
                    <th scope="col" class="py-1 text-left font-normal">
                        <span class="sr-only">Source</span>
                    </th>
                    <th scope="col" class="py-1 text-right font-normal">
                        Generations
                    </th>
                    <th scope="col" class="py-1 text-right font-normal">
                        Cost
                    </th>
                </tr>
            </thead>
            <tbody class="font-mono tabular-nums">
                <tr>
                    <th
                        scope="row"
                        class="py-0.5 text-left font-sans font-normal"
                    >
                        Ours
                    </th>
                    <td class="py-0.5 text-right">
                        {{ day.ours.generations }}
                    </td>
                    <td class="py-0.5 text-right">{{ day.ours.cost }}</td>
                </tr>
                <tr>
                    <th
                        scope="row"
                        class="py-0.5 text-left font-sans font-normal"
                    >
                        Pixelforge
                    </th>
                    <td class="py-0.5 text-right">
                        {{ day.theirs.generations }}
                    </td>
                    <td class="py-0.5 text-right">{{ day.theirs.cost }}</td>
                </tr>
                <tr class="font-medium">
                    <th
                        scope="row"
                        class="py-0.5 text-left font-sans font-medium"
                    >
                        Difference
                    </th>
                    <td class="py-0.5 text-right">
                        {{ signed(day.diff.generations) }}
                    </td>
                    <td class="py-0.5 text-right">{{ day.diff.cost }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
