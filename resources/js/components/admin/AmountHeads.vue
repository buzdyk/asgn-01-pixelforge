<script setup lang="ts">
// The heads of the amount columns, in the order of AmountCells.
const { generations = true } = defineProps<{
    generations?: boolean;
}>();
</script>

<template>
    <th v-if="generations" scope="col" class="px-3 py-2 text-right font-medium">
        Generations
    </th>
    <th scope="col" class="px-3 py-2 text-right font-medium">Charged</th>
    <th scope="col" class="px-3 py-2 text-right font-medium">Provider cost</th>
    <th scope="col" class="px-3 py-2 text-right font-medium">Profit</th>
</template>
