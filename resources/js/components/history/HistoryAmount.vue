<script setup lang="ts">
import ExactAmount from '@/components/ExactAmount.vue';

defineProps<{
    label: string;
    amount: string;
    exact: string;
}>();
</script>

<template>
    <div
        class="flex items-baseline justify-between gap-3 text-sm sm:justify-end"
    >
        <dt class="text-muted-foreground">{{ label }}</dt>
        <dd class="font-medium tabular-nums">
            <ExactAmount :amount="amount" :exact="exact" />
        </dd>
    </div>
</template>
