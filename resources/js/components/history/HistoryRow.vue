<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { estimateExact, estimateText } from '@/components/history/estimate';
import FailureNote from '@/components/history/FailureNote.vue';
import HistoryAmount from '@/components/history/HistoryAmount.vue';
import HistoryImage from '@/components/history/HistoryImage.vue';
import StatusBadge from '@/components/history/StatusBadge.vue';
import type { HistoryRow } from '@/components/history/types';
import { show } from '@/routes/generations';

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

const estimate = computed(() => estimateText(props.row.estimate));
const exactEstimate = computed(() => estimateExact(props.row.estimate));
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
                <Link
                    :href="show(row.id)"
                    class="rounded-sm text-sm font-medium break-words underline-offset-4 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/50"
                >
                    {{ row.prompt }}
                </Link>
                <p class="text-xs text-muted-foreground">
                    {{ row.size }} · {{ row.quality }} quality ·
                    <time :datetime="row.created_at">{{ createdAt }}</time>
                </p>
                <!-- A terminal status never changes, so only an in-flight one goes stale. -->
                <StatusBadge
                    :status="row.status"
                    :waiting-for-slot="row.waiting_for_slot"
                    :stale="stale && !row.is_terminal"
                    :failure="row.failure"
                />
                <FailureNote
                    v-if="row.failure"
                    :generation-id="row.id"
                    :failure="row.failure"
                />
            </div>

            <dl class="flex shrink-0 flex-col gap-1 sm:items-end">
                <HistoryAmount
                    label="Estimate"
                    :amount="estimate"
                    :exact="exactEstimate"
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
