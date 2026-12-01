<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
</script>

<template>
    <Head title="Admin" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <Heading
            title="Admin"
            description="Pages for operators. Only admins see them."
        />

        <p class="text-sm text-muted-foreground">
            The usage report comes here. There is nothing to show yet.
        </p>
    </div>
</template>
