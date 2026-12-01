<script setup lang="ts">
import type { EstimateRange } from '@/components/generate/types';
import type { TokenType } from '@/components/generation/types';
import { estimateExact, estimateText } from '@/components/history/estimate';
import HistoryAmount from '@/components/history/HistoryAmount.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { EstimateState } from '@/composables/useEstimate';

defineProps<{
    state: EstimateState;
}>();

defineEmits<{
    retry: [];
}>();

const labels: Record<TokenType, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Reasoning',
};

// A part with one possible amount shows that amount, also in its tooltip.
function exactOf(range: EstimateRange): string {
    return range.min_exact === range.max_exact
        ? range.min_exact
        : estimateExact(range);
}
</script>

<template>
    <TooltipProvider>
        <div class="grid min-w-0 gap-2 text-sm" data-test="estimate-panel">
            <div role="status" class="grid gap-1">
                <p
                    v-if="state.kind === 'estimating'"
                    class="flex items-center gap-2 text-muted-foreground"
                >
                    <Spinner aria-hidden="true" />
                    Estimating…
                </p>

                <template v-else-if="state.kind === 'ready'">
                    <dl>
                        <HistoryAmount
                            label="Estimate"
                            :amount="estimateText(state.estimate)"
                            :exact="estimateExact(state.estimate)"
                            class="justify-start! text-base"
                        />
                    </dl>
                    <p
                        v-if="state.estimate.source !== 'fresh'"
                        class="font-medium"
                    >
                        Prices may be out of date.
                    </p>
                </template>

                <template v-else>
                    <p class="font-medium">Estimate unavailable</p>
                    <p class="text-muted-foreground">{{ state.reason }}</p>
                    <p class="text-muted-foreground">
                        You can still generate: the price is estimated again
                        when you submit.
                    </p>
                </template>
            </div>

            <Button
                v-if="state.kind === 'unavailable'"
                type="button"
                variant="outline"
                size="sm"
                class="justify-self-start"
                @click="$emit('retry')"
            >
                Estimate again
            </Button>

            <div
                v-if="state.kind === 'ready'"
                class="grid gap-1 text-xs text-muted-foreground"
            >
                <p>
                    The final price depends on how much the model reasons. You
                    pay the actual cost.
                </p>
                <dl
                    class="grid gap-0.5 [&>div]:justify-between! [&>div]:text-xs"
                >
                    <HistoryAmount
                        v-for="part in state.estimate.parts"
                        :key="part.type"
                        :label="labels[part.type]"
                        :amount="estimateText(part)"
                        :exact="exactOf(part)"
                    />
                </dl>
                <p>Rounded parts can differ from the total by $0.0001.</p>
            </div>
        </div>
    </TooltipProvider>
</template>
