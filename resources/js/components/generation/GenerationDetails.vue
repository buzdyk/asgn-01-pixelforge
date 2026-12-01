<script setup lang="ts">
import type { GenerationDetail } from '@/components/generation/types';

defineProps<{
    generation: GenerationDetail;
}>();
</script>

<template>
    <dl class="flex flex-col gap-3 text-sm">
        <div class="flex flex-col gap-1">
            <dt class="text-muted-foreground">Prompt</dt>
            <dd class="break-words whitespace-pre-wrap">
                {{ generation.prompt }}
            </dd>
        </div>
        <div class="flex gap-6">
            <div class="flex flex-col gap-1">
                <dt class="text-muted-foreground">Size</dt>
                <dd class="tabular-nums">{{ generation.size }}</dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="text-muted-foreground">Quality</dt>
                <dd class="capitalize">{{ generation.quality }}</dd>
            </div>
        </div>
        <div class="flex flex-col gap-1">
            <dt class="text-muted-foreground">Reference images</dt>
            <dd v-if="generation.reference_images.length === 0">None</dd>
            <dd v-else>
                <ul class="flex flex-col gap-1">
                    <li
                        v-for="url in generation.reference_images"
                        :key="url"
                        class="break-all"
                    >
                        <a
                            :href="url"
                            target="_blank"
                            rel="noopener noreferrer nofollow"
                            class="underline underline-offset-4"
                        >
                            {{ url }}
                        </a>
                    </li>
                </ul>
            </dd>
        </div>
    </dl>
</template>
