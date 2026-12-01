<script setup lang="ts">
import { ref } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

defineProps<{
    amount: string;
    exact: string;
}>();

const open = ref(false);

// A touch never hovers, and the tooltip trigger ignores touch moves: a tap toggles the
// exact value. A tap outside or a blur closes it, as for a mouse.
function toggleOnTouch(event: PointerEvent) {
    if (event.pointerType === 'touch') {
        open.value = !open.value;
    }
}
</script>

<template>
    <Tooltip v-model:open="open" disable-closing-trigger>
        <TooltipTrigger as-child>
            <span
                tabindex="0"
                class="cursor-help underline decoration-dotted underline-offset-4 outline-none focus-visible:rounded-sm focus-visible:ring-[3px] focus-visible:ring-ring/50"
                @pointerup="toggleOnTouch"
            >
                {{ amount }}
            </span>
        </TooltipTrigger>
        <TooltipContent>Exact: {{ exact }}</TooltipContent>
    </Tooltip>
</template>
