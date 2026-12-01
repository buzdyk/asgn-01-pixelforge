<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
</script>

<template>
    <Head title="History" />

    <div class="flex flex-1 flex-col p-4">
        <Heading
            title="History"
            description="Your past generations, their status, and what each one cost."
        />
    </div>
</template>
