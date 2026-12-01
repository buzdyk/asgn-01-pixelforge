<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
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
                    <Spinner v-if="form.processing" />
                    Try again
                </Button>
                <!-- The cost before the click (ui.md §1): an estimate at the current prices. -->
                <dl v-if="failure.retry_estimate" data-test="retry-estimate">
                    <HistoryAmount
                        label="Estimate"
                        :amount="estimateText(failure.retry_estimate)"
                        :exact="estimateExact(failure.retry_estimate)"
                        class="justify-start!"
                    />
                </dl>
            </div>
            <p
                v-if="failure.retry_estimate"
                class="text-xs text-muted-foreground"
            >
                At current prices. The final price depends on how much the model
                reasons. You pay the actual cost.
            </p>
        </template>
    </div>
</template>
