<script setup lang="ts">
import { computed } from 'vue';
import GenerationBreakdown from '@/components/generation/GenerationBreakdown.vue';
import type { GenerationDetail } from '@/components/generation/types';
import { estimateExact, estimateText } from '@/components/history/estimate';
import HistoryAmount from '@/components/history/HistoryAmount.vue';

const props = defineProps<{
    generation: GenerationDetail;
}>();

const estimate = computed(() => estimateText(props.generation.estimate));
const exactEstimate = computed(() => estimateExact(props.generation.estimate));
</script>

<template>
    <div class="flex flex-col gap-3">
        <dl class="flex flex-col gap-1 [&>div]:justify-between!">
            <HistoryAmount
                label="Estimate"
                :amount="estimate"
                :exact="exactEstimate"
            />
            <HistoryAmount
                v-if="generation.charge?.kind === 'charged'"
                label="Charged"
                :amount="generation.charge.amount"
                :exact="generation.charge.exact"
            />
            <HistoryAmount
                v-else-if="generation.charge?.kind === 'free'"
                label="Free (failed)"
                :amount="generation.charge.amount"
                :exact="generation.charge.exact"
            />
        </dl>

        <p v-if="!generation.is_terminal" class="text-xs text-muted-foreground">
            The charge is known once the image is done. It depends on the tokens
            used, so it can differ from the estimate.
        </p>

        <GenerationBreakdown
            v-if="generation.breakdown && generation.charge?.kind === 'charged'"
            :lines="generation.breakdown.lines"
            :total="generation.charge.amount"
            :total-exact="generation.charge.exact"
        />
    </div>
</template>
