<script setup lang="ts">
import { Image, ImageOff, LoaderCircle } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';

const props = defineProps<{
    url: string | null;
    expired: boolean;
    alt: string;
    /** The size of the generation, "1024x1536": the box keeps its ratio before the image loads. */
    size: string;
    isTerminal: boolean;
}>();

// The URL that failed to load in the browser: it shows as expired, like a URL past its expiry.
const brokenUrl = ref<string | null>(null);
const image = ref<HTMLImageElement | null>(null);

// The server-rendered <img> can fail before hydration attaches @error: check it once mounted.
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

const ratio = computed(() => {
    const match = /^(\d+)x(\d+)$/.exec(props.size);

    return match ? { width: match[1], height: match[2] } : null;
});

// A tall image fits in 70% of the viewport height, so the details stay in reach.
const boxStyle = computed(() =>
    ratio.value
        ? {
              aspectRatio: `${ratio.value.width} / ${ratio.value.height}`,
              maxWidth: `min(100%, calc(70vh * ${ratio.value.width} / ${ratio.value.height}))`,
          }
        : { aspectRatio: '1 / 1' },
);

const placeholder = computed(() => {
    if (expired.value) {
        return {
            icon: ImageOff,
            text: 'Image expired',
            hint: 'The link to this image is no longer valid.',
        };
    }

    if (!props.isTerminal) {
        return {
            icon: LoaderCircle,
            text: 'Image not ready yet',
            hint: 'It shows here once the generation is done.',
            spin: true,
        };
    }

    return { icon: Image, text: 'No image', hint: null };
});
</script>

<template>
    <div
        class="relative mx-auto w-full overflow-hidden rounded-lg border bg-muted"
        :style="boxStyle"
    >
        <img
            v-if="shown"
            ref="image"
            :key="shown"
            :src="shown"
            :alt="alt"
            :width="ratio?.width"
            :height="ratio?.height"
            class="absolute inset-0 size-full object-contain"
            @error="brokenUrl = shown"
        />
        <div
            v-else
            class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-4 text-center text-muted-foreground"
        >
            <component
                :is="placeholder.icon"
                class="size-8"
                :class="{ 'animate-spin': placeholder.spin }"
                aria-hidden="true"
            />
            <p class="text-sm font-medium">{{ placeholder.text }}</p>
            <p v-if="placeholder.hint" class="text-xs">
                {{ placeholder.hint }}
            </p>
        </div>
    </div>
</template>
