<script setup lang="ts">
type Props = {
    class?: string;
};

const props = defineProps<Props>();
</script>

<template>
    <main
        class="mx-auto flex h-full w-full max-w-7xl flex-1 flex-col gap-4 rounded-xl"
        :class="props.class"
    >
        <slot />
    </main>
</template>
