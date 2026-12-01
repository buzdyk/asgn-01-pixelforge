<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { retry } from '@/actions/App/Http/Controllers/GenerationController';
import { estimateExact, estimateText } from '@/components/history/estimate';
import HistoryAmount from '@/components/history/HistoryAmount.vue';
import type { HistoryRow } from '@/components/history/types';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    generationId: string;
    failure: NonNullable<HistoryRow['failure']>;
}>();

const form = useForm({});

function tryAgain(): void {
    // A second click can land before Vue renders the button disabled.
    if (form.processing) {
        return;
    }

    form.submit(retry(props.generationId));
}
</script>

<template>
    <div class="flex flex-col items-start gap-2">
        <!-- The server picks the message by the error code; never the provider text. -->
        <p class="text-sm break-words text-red-900 dark:text-red-200">
            {{ failure.message }}
            <span class="text-muted-foreground">{{ failure.note }}</span>
        </p>
        <template v-if="failure.can_retry">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="form.processing"
                    :aria-busy="form.processing"
                    data-test="retry-button"
                    @click="tryAgain"
                >
                    <!-- The spinner takes the place of the icon, so the button keeps its width
                         and the cost next to it does not move. A move left its dotted underline
                         behind on screen. -->
                    <Spinner v-if="form.processing" />
                    <RotateCcw v-else aria-hidden="true" />
                    Try again
                </Button>
                <!-- The cost before the click (ui.md §1): an estimate at the cached prices.
                     The range never splits; in a narrow row the amount goes below its label. -->
                <dl v-if="failure.retry_estimate" data-test="retry-estimate">
                    <HistoryAmount
                        label="Try again, estimate"
                        :amount="estimateText(failure.retry_estimate)"
                        :exact="estimateExact(failure.retry_estimate)"
                        class="flex-wrap justify-start! gap-y-0.5 [&_dd]:whitespace-nowrap"
                    />
                </dl>
            </div>
            <div
                v-if="failure.retry_estimate"
                class="grid gap-1 text-xs text-muted-foreground"
            >
                <!-- The same note as the estimate of the Generate form (EstimatePanel). -->
                <p
                    v-if="failure.retry_estimate.source !== 'fresh'"
                    class="font-medium text-foreground"
                    data-test="retry-estimate-out-of-date"
                >
                    Prices may be out of date.
                </p>
                <p>
                    The final price depends on how much the model reasons. You
                    pay the actual cost.
                </p>
            </div>
        </template>
    </div>
</template>
