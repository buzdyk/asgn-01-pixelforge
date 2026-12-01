<script setup lang="ts">
import { computed } from 'vue';
import type { GenerationDetail } from '@/components/generation/types';

const props = defineProps<{
    generation: GenerationDetail;
}>();

const dateTime = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'medium',
});

// The last row names how the work ended: a failed generation has failed at its completed_at,
// a rejected one never reached Pixelforge and has its rejected_at.
const steps = computed(() => {
    const { status, timeline } = props.generation;
    const end =
        status === 'rejected'
            ? { label: 'Rejected', at: timeline.rejected_at }
            : {
                  label: status === 'failed' ? 'Failed' : 'Completed',
                  at: timeline.completed_at,
              };

    return [
        { label: 'Created', at: timeline.created_at },
        { label: 'Queued', at: timeline.queued_at },
        { label: 'Started', at: timeline.started_at },
        end,
    ];
});
</script>

<template>
    <ol class="flex flex-col gap-2 text-sm">
        <li
            v-for="step in steps"
            :key="step.label"
            class="flex items-baseline justify-between gap-3"
        >
            <span class="text-muted-foreground">{{ step.label }}</span>
            <time v-if="step.at" :datetime="step.at" class="tabular-nums">
                {{ dateTime.format(new Date(step.at)) }}
            </time>
            <span
                v-else-if="generation.is_terminal"
                class="text-muted-foreground"
            >
                Skipped
            </span>
            <span v-else class="text-muted-foreground">Not yet</span>
        </li>
    </ol>
</template>
