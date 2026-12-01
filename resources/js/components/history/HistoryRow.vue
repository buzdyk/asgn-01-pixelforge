<script setup lang="ts">
import { computed } from 'vue';
import HistoryAmount from '@/components/history/HistoryAmount.vue';
import HistoryImage from '@/components/history/HistoryImage.vue';
import StatusBadge from '@/components/history/StatusBadge.vue';
import type { HistoryRow } from '@/components/history/types';

const props = defineProps<{
    row: HistoryRow;
    stale: boolean;
}>();

const dateTime = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

const createdAt = computed(() =>
    dateTime.format(new Date(props.row.created_at)),
);

const estimate = computed(() =>
    props.row.estimate.min === props.row.estimate.max
        ? props.row.estimate.min
        : `${props.row.estimate.min} – ${props.row.estimate.max}`,
);
const estimateExact = computed(
    () => `${props.row.estimate.min_exact} – ${props.row.estimate.max_exact}`,
);
</script>

<template>
    <li class="flex gap-3 rounded-lg border p-3 sm:gap-4 sm:p-4">
        <HistoryImage
            :url="row.image.url"
            :expired="row.image.expired"
            :alt="row.prompt"
        />

        <div
            class="flex min-w-0 flex-1 flex-col gap-3 sm:flex-row sm:justify-between"
        >
            <div class="flex min-w-0 flex-col gap-1.5">
                <p class="text-sm font-medium break-words">{{ row.prompt }}</p>
                <p class="text-xs text-muted-foreground">
                    {{ row.size }} · {{ row.quality }} quality ·
                    <time :datetime="row.created_at">{{ createdAt }}</time>
                </p>
                <!-- A terminal status never changes, so only an in-flight one goes stale. -->
                <StatusBadge
                    :status="row.status"
                    :waiting-for-slot="row.waiting_for_slot"
                    :stale="stale && !row.is_terminal"
                />
            </div>

            <dl class="flex shrink-0 flex-col gap-1 sm:items-end">
                <HistoryAmount
                    label="Estimate"
                    :amount="estimate"
                    :exact="estimateExact"
                />
                <HistoryAmount
                    v-if="row.charge?.kind === 'charged'"
                    label="Charged"
                    :amount="row.charge.amount"
                    :exact="row.charge.exact"
                />
                <HistoryAmount
                    v-else-if="row.charge?.kind === 'free'"
                    label="Free (failed)"
                    :amount="row.charge.amount"
                    :exact="row.charge.exact"
                />
            </dl>
        </div>
    </li>
</template>
