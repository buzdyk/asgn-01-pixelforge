<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { store } from '@/actions/App/Http/Controllers/GenerationController';
import PromptField from '@/components/generate/PromptField.vue';
import QualityOptions from '@/components/generate/QualityOptions.vue';
import ReferenceImageRows from '@/components/generate/ReferenceImageRows.vue';
import SizeOptions from '@/components/generate/SizeOptions.vue';
import type { GenerateForm } from '@/components/generate/types';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { shiftRowErrors } from '@/lib/rowErrors';

const form = useForm<GenerateForm>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});

// The server keys the error of a row by its index: reference_images.N.
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const rowErrors = computed(() =>
    form.reference_images.map(
        (_, index) => errors.value[`reference_images.${index}`],
    ),
);

// After a removal the indexes shift: move each row error with its row.
function shiftErrors(removed: number): void {
    const { stale, shifted } = shiftRowErrors(
        errors.value,
        'reference_images',
        removed,
    );

    // clearErrors() with no field clears every error, not none.
    if (stale.length > 0) {
        form.clearErrors(...(stale as (keyof GenerateForm)[]));
    }

    form.setError(shifted as Partial<Record<keyof GenerateForm, string>>);
}

function submit(): void {
    // One click, one request: a second click while the first is in flight does nothing.
    if (form.processing) {
        return;
    }

    form.submit(store());
}
</script>

<template>
    <Head title="Generate" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <Heading
            title="Generate"
            description="Describe an image, see what it costs, and generate it."
        />

        <form
            class="grid w-full max-w-2xl gap-6"
            novalidate
            @submit.prevent="submit"
        >
            <PromptField v-model="form.prompt" :error="form.errors.prompt" />

            <SizeOptions v-model="form.size" :error="form.errors.size" />

            <QualityOptions
                v-model="form.quality"
                :error="form.errors.quality"
            />

            <ReferenceImageRows
                v-model="form.reference_images"
                :error="form.errors.reference_images"
                :row-errors="rowErrors"
                @removed="shiftErrors"
            />

            <div>
                <Button
                    type="submit"
                    class="w-full sm:w-auto"
                    :disabled="form.processing"
                    :aria-busy="form.processing"
                    data-test="generate-button"
                >
                    <Spinner v-if="form.processing" />
                    Generate
                </Button>
            </div>
        </form>
    </div>
</template>
