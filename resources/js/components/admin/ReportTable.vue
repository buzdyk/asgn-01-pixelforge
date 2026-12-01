<script setup lang="ts">
// The frame of each table of the report: a caption, a header row, the rows, and
// a totals row. It scrolls sideways on a narrow screen.
defineProps<{
    caption: string;
}>();
</script>

<template>
    <div class="overflow-x-auto rounded-lg border">
        <table class="w-full text-sm">
            <caption class="sr-only">
                {{ caption }}
            </caption>
            <thead class="bg-muted/50 text-left whitespace-nowrap">
                <slot name="head" />
            </thead>
            <tbody class="divide-y">
                <slot />
            </tbody>
            <tfoot class="border-t-2 bg-muted/50 font-medium">
                <slot name="foot" />
            </tfoot>
        </table>
    </div>
</template>
