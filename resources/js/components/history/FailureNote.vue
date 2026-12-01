<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { retry } from '@/actions/App/Http/Controllers/GenerationController';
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

    // The server makes the copy; it redirects to History.
    form.submit(retry(props.generationId), { preserveScroll: true });
}
</script>

<template>
    <div class="flex flex-col items-start gap-2">
        <!-- The server picks the message by the error code; never the provider text. -->
        <p class="text-sm break-words text-red-900 dark:text-red-200">
            {{ failure.message }}
            <span class="text-muted-foreground">{{ failure.note }}</span>
        </p>
        <Button
            v-if="failure.can_retry"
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
    </div>
</template>
