<script setup lang="ts">
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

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
        <dd>
            <Tooltip>
                <TooltipTrigger as-child>
                    <span
                        tabindex="0"
                        class="cursor-help font-medium tabular-nums underline decoration-dotted underline-offset-4 outline-none focus-visible:rounded-sm focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    >
                        {{ amount }}
                    </span>
                </TooltipTrigger>
                <TooltipContent>Exact: {{ exact }}</TooltipContent>
            </Tooltip>
        </dd>
    </div>
</template>
