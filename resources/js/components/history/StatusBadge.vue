<script setup lang="ts">
import {
    CircleAlert,
    CircleCheck,
    CircleHelp,
    Clock,
    LoaderCircle,
} from '@lucide/vue';
import { computed } from 'vue';
import type { Component } from 'vue';
import { cn } from '@/lib/utils';

const props = defineProps<{
    status: string;
    waitingForSlot: boolean;
    stale: boolean;
    failure?: { message: string; note: string } | null;
}>();

type Look = { label: string; icon: Component; class: string; spin?: boolean };

const inFlight =
    'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100';
const failed =
    'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100';

const looks: Record<string, Look> = {
    pending: { label: 'Waiting', icon: Clock, class: inFlight },
    queued: { label: 'Queued', icon: Clock, class: inFlight },
    processing: {
        label: 'Processing',
        icon: LoaderCircle,
        class: inFlight,
        spin: true,
    },
    succeeded: {
        label: 'Succeeded',
        icon: CircleCheck,
        class: 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100',
    },
    failed: { label: 'Failed', icon: CircleAlert, class: failed },
    rejected: { label: 'Rejected', icon: CircleAlert, class: failed },
};

const unknown: Look = {
    label: 'Unknown',
    icon: CircleHelp,
    class: 'border-neutral-300 bg-neutral-50 text-neutral-900 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-100',
};

// A pending row that waits for a free slot of the provider: the app retries by itself.
const waitingForSlot: Look = {
    label: 'Waiting for a free slot',
    icon: Clock,
    class: inFlight,
};

const look = computed(() =>
    props.status === 'pending' && props.waitingForSlot
        ? waitingForSlot
        : (looks[props.status] ?? unknown),
);
</script>

<template>
    <!-- One region per row, always mounted: a screen reader announces a change to a region that
         is already on the page, not a region that appears with its text. A poll that fails the
         row changes the label and adds the reason here, in one step. -->
    <div role="status" class="flex flex-col items-start gap-1.5">
        <span class="inline-flex flex-wrap items-center gap-1.5">
            <span
                :class="
                    cn(
                        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                        look.class,
                        stale && 'border-dashed opacity-70',
                    )
                "
                :data-stale="stale ? 'true' : undefined"
            >
                <component
                    :is="look.icon"
                    class="size-3.5 shrink-0"
                    :class="{ 'animate-spin': look.spin && !stale }"
                    aria-hidden="true"
                />
                {{ look.label }}
            </span>
            <span v-if="stale" class="text-xs text-muted-foreground">
                (not current)
            </span>
        </span>
        <p
            v-if="failure"
            class="text-sm break-words text-red-900 dark:text-red-200"
        >
            {{ failure.message }}
            <span class="text-muted-foreground">{{ failure.note }}</span>
        </p>
    </div>
</template>
