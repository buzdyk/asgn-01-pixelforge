<script setup lang="ts">
import { Plus, X as RemoveIcon } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { REFERENCE_IMAGES_MAX } from './types';

defineProps<{
    /** The error of the list itself (reference_images). */
    error?: string;
    /** The error of each row by its index (reference_images.N). */
    rowErrors: (string | undefined)[];
    /** A submit is in flight: a removal now would shift the rows under the errors of the response. */
    processing?: boolean;
}>();

const emit = defineEmits<{
    removed: [index: number];
}>();

// Bound, not static: vue-tsc 3.3 reads the // of a static attribute as a comment.
const placeholder = 'https://example.com/image.png';

const urls = defineModel<string[]>({ required: true });

// A stable key for each row: the URLs can repeat or be empty, and a row can go from the middle.
let nextId = 0;
const ids = ref<number[]>(urls.value.map(() => nextId++));
const rows = computed(() =>
    urls.value.map((url, index) => ({
        id: `reference-image-${ids.value[index]}`,
        index,
        url,
    })),
);
const addButton = useTemplateRef<{ $el: HTMLElement }>('addButton');

async function add(): Promise<void> {
    if (urls.value.length >= REFERENCE_IMAGES_MAX) {
        return;
    }

    urls.value = [...urls.value, ''];
    ids.value = [...ids.value, nextId++];

    await nextTick();
    document.getElementById(`reference-image-${ids.value.at(-1)}`)?.focus();
}

async function remove(index: number): Promise<void> {
    urls.value = urls.value.filter((_, i) => i !== index);
    ids.value = ids.value.filter((_, i) => i !== index);
    emit('removed', index);

    await nextTick();
    addButton.value?.$el.focus();
}

function update(index: number, value: string | number): void {
    urls.value = urls.value.map((url, i) =>
        i === index ? String(value) : url,
    );
}
</script>

<template>
    <fieldset
        id="reference-images"
        class="grid gap-2"
        aria-describedby="reference-images-hint reference-images-error"
    >
        <legend class="mb-2 text-sm leading-none font-medium">
            Reference images
        </legend>
        <p id="reference-images-hint" class="text-sm text-muted-foreground">
            Up to {{ REFERENCE_IMAGES_MAX }} image URLs (http or https)
        </p>

        <ul v-if="urls.length > 0" class="grid gap-3">
            <li v-for="row in rows" :key="row.id" class="grid gap-1">
                <Label :for="row.id"> Image {{ row.index + 1 }} URL </Label>
                <div class="flex items-center gap-2">
                    <Input
                        :id="row.id"
                        :model-value="row.url"
                        type="url"
                        inputmode="url"
                        autocomplete="off"
                        :placeholder="placeholder"
                        :aria-invalid="rowErrors[row.index] ? true : undefined"
                        :aria-describedby="`${row.id}-error reference-images-error`"
                        @update:model-value="update(row.index, $event)"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="processing"
                        :aria-label="`Remove reference image ${row.index + 1}`"
                        @click="remove(row.index)"
                    >
                        <RemoveIcon />
                    </Button>
                </div>
                <InputError
                    :id="`${row.id}-error`"
                    :message="rowErrors[row.index]"
                />
            </li>
        </ul>

        <InputError id="reference-images-error" :message="error" />

        <div>
            <Button
                id="reference-images-add"
                ref="addButton"
                type="button"
                aria-describedby="reference-images-error"
                variant="outline"
                :disabled="processing || urls.length >= REFERENCE_IMAGES_MAX"
                @click="add"
            >
                <Plus />
                Add reference image
            </Button>
        </div>
    </fieldset>
</template>
