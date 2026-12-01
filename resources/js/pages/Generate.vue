<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
</script>

<template>
    <Head title="Generate" />

    <div class="flex flex-1 flex-col p-4">
        <Heading
            title="Generate"
            description="Describe an image, see what it costs, and generate it."
        />
    </div>
</template>
