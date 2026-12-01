<script setup lang="ts">
import { Image, ImageOff } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';

const props = defineProps<{
    url: string | null;
    expired: boolean;
    alt: string;
}>();

// The URL that failed to load in the browser: it shows as expired, like a URL past its expiry.
const brokenUrl = ref<string | null>(null);
const image = ref<HTMLImageElement | null>(null);

// The server-rendered <img> can fail before hydration attaches @error: check it once mounted.
// A lazy image not requested yet is not complete, so @error handles it later.
onMounted(() => {
    if (image.value?.complete && image.value.naturalWidth === 0) {
        brokenUrl.value = shown.value;
    }
});

const shown = computed(() =>
    props.url !== null && props.url !== brokenUrl.value ? props.url : null,
);
const expired = computed(
    () => props.expired || (props.url !== null && shown.value === null),
);
</script>

<template>
    <div
        class="size-20 shrink-0 overflow-hidden rounded-md border bg-muted sm:size-24"
    >
        <img
            v-if="shown"
            ref="image"
            :key="shown"
            :src="shown"
            :alt="alt"
            loading="lazy"
            class="size-full object-cover"
            @error="brokenUrl = shown"
        />
        <div
            v-else
            class="flex size-full flex-col items-center justify-center gap-1 p-1 text-center text-xs text-muted-foreground"
        >
            <ImageOff v-if="expired" class="size-5" aria-hidden="true" />
            <Image v-else class="size-5" aria-hidden="true" />
            <span>{{ expired ? 'Image expired' : 'No image' }}</span>
        </div>
    </div>
</template>
