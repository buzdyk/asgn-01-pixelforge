<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { computed, watch } from 'vue';
import RetryGenerationController from '@/actions/App/Http/Controllers/RetryGenerationController';
import CreditsNotice from '@/components/CreditsNotice.vue';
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

// The balance does not cover the max of the estimate of the copy: the button is off before the
// click (ui.md §1), as Generate is. With no estimate, the submit decides. The server sends the
// flag again after a purchase (its redirect back reloads the page) and with each poll.
const short = computed(
    () =>
        props.failure.retry_estimate !== null &&
        props.failure.retry_affordable === false,
);

// The refusal of a "Try again" that the balance does not cover (ADR 0011): no copy was made.
const creditsError = computed(
    () => (form.errors as Record<string, string | undefined>).credits,
);

// A purchase changes the shared balance: the refusal no longer holds, so it goes.
const page = usePage();
watch(
    () => page.props.auth.balance,
    () => {
        form.clearErrors();
    },
);

function tryAgain(): void {
    // A second click can land before Vue renders the button disabled.
    if (form.processing || short.value) {
        return;
    }

    // A refusal keeps the scroll, so its alert stays in view on a long History page; the
    // redirect to History of a success starts at the top.
    form.submit(RetryGenerationController(props.generationId), {
        preserveScroll: 'errors',
    });
}
</script>

<template>
    <!-- Only the retry part: the reason is in the status region of StatusBadge, so a poll that
         fails the row changes a region that is already on the page. -->
    <div v-if="failure.can_retry" class="flex flex-col items-start gap-2">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="form.processing || short"
                :aria-busy="form.processing"
                data-test="retry-button"
                @click="tryAgain"
            >
                <!-- The spinner takes the place of the icon, so the button keeps its width
                         and the cost next to it does not move. -->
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
                The final price depends on how much the model reasons. You pay
                the actual cost.
            </p>
        </div>
        <CreditsNotice
            v-if="short || creditsError"
            :short="short"
            :error="creditsError"
        />
    </div>
</template>
