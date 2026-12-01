<script setup lang="ts">
import type { HistoryRow } from '@/components/history/types';

defineProps<{
    failure: NonNullable<HistoryRow['failure']>;
}>();
</script>

<template>
    <!-- The server picks the message by the error code; never the provider text. -->
    <p role="status" class="text-sm break-words text-red-900 dark:text-red-200">
        {{ failure.message }}
        <span class="text-muted-foreground">{{ failure.note }}</span>
    </p>
</template>
