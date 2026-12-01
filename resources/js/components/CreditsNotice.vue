<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import BuyCreditsDialog from '@/components/BuyCreditsDialog.vue';

defineProps<{
    /** The estimate max is above the balance: the action is off before the click. */
    short: boolean;
    /** The refusal of the server, when the submit itself found too few credits. */
    error?: string;
}>();

const page = usePage();
</script>

<template>
    <div class="grid gap-2 text-sm" data-test="credits-notice">
        <p v-if="page.props.auth.balance !== null">
            <span class="text-muted-foreground">Available balance</span>
            {{ ' ' }}
            <span
                class="font-medium tabular-nums"
                data-test="available-balance"
                >{{ page.props.auth.balance }}</span
            >
        </p>
        <div
            v-if="short || error"
            role="alert"
            class="flex flex-wrap items-center gap-x-3 gap-y-2"
            data-test="not-enough-credits"
        >
            <p class="text-red-600 dark:text-red-400">
                <span class="font-medium">{{
                    error ?? 'Not enough credits.'
                }}</span>
                Your balance must cover the highest price of the estimate.
            </p>
            <BuyCreditsDialog inline :packs="page.props.creditPacks" />
        </div>
    </div>
</template>
