<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ImagePlus } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { generate } from '@/routes';
</script>

<template>
    <div
        class="flex flex-col items-center gap-3 rounded-lg border border-dashed p-8 text-center"
    >
        <ImagePlus class="size-8 text-muted-foreground" aria-hidden="true" />
        <h2 class="text-base font-medium">No generations yet</h2>
        <p class="max-w-sm text-sm text-muted-foreground">
            Each image you generate shows up here, with its status and what it
            cost.
        </p>
        <Button as-child>
            <Link :href="generate()">Generate an image</Link>
        </Button>
    </div>
</template>
