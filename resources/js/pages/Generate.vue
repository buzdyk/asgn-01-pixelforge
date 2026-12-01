<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, watch } from 'vue';
import { store } from '@/actions/App/Http/Controllers/GenerationController';
import EstimatePanel from '@/components/generate/EstimatePanel.vue';
import PromptField from '@/components/generate/PromptField.vue';
import QualityOptions from '@/components/generate/QualityOptions.vue';
import ReferenceImageRows from '@/components/generate/ReferenceImageRows.vue';
import SizeOptions from '@/components/generate/SizeOptions.vue';
import type { GenerateForm } from '@/components/generate/types';
import CreditsNotice from '@/components/CreditsNotice.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useEstimate } from '@/composables/useEstimate';
import { shiftRowErrors } from '@/lib/rowErrors';

const form = useForm<GenerateForm>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});

// A preview only: the submit estimates again on the server and stores its own result.
const { state: estimate, refresh: refreshEstimate } = useEstimate(() => ({
    prompt: form.prompt,
    size: form.size,
    quality: form.quality,
    reference_image_count: form.reference_images.length,
}));

// Generate is off when the balance does not cover the max of a ready estimate. An unavailable
// estimate leaves it on: the submit checks the balance again (ADR 0011).
const short = computed(
    () =>
        estimate.value.kind === 'ready' && !estimate.value.estimate.affordable,
);

function clearCreditsError(): void {
    form.clearErrors('credits' as keyof GenerateForm);
}

// A purchase changes the shared balance: ask again whether it covers the estimate.
const page = usePage();
watch(
    () => page.props.auth.balance,
    () => {
        clearCreditsError();
        refreshEstimate();
    },
);

// The refusal of the server holds for the inputs it refused, until an estimate says the
// balance covers them.
watch(
    [
        () => form.prompt,
        () => form.size,
        () => form.quality,
        () => form.reference_images.length,
    ],
    clearCreditsError,
);
watch(estimate, (state) => {
    if (state.kind === 'ready' && state.estimate.affordable) {
        clearCreditsError();
    }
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

// The field of the first error, in the order of the form.
function firstInvalidField(): HTMLElement | null {
    const rowInputs = document.querySelectorAll<HTMLInputElement>(
        '#reference-images input[type="url"]',
    );
    const row = rowErrors.value.findIndex(Boolean);

    if (errors.value.prompt) {
        return document.getElementById('prompt');
    }

    if (errors.value.size) {
        return document.querySelector('input[name="size"]:checked');
    }

    if (errors.value.quality) {
        return document.querySelector('input[name="quality"]:checked');
    }

    if (row !== -1) {
        return rowInputs[row] ?? null;
    }

    if (errors.value.reference_images) {
        return rowInputs[0] ?? document.getElementById('reference-images-add');
    }

    return null;
}

function submit(): void {
    // A second click can land before Vue renders the button disabled.
    if (form.processing || short.value) {
        return;
    }

    let failed = false;

    form.submit(store(), {
        onError: (errors) => {
            failed = true;

            // The balance did not cover the max: the estimate that let Generate on is stale.
            if (errors.credits) {
                refreshEstimate();
            }
        },
        // Move focus to the first error, so a screen reader reads it. Not in onError: the add
        // button, a focus target, stays disabled until the request finishes.
        onFinish: async () => {
            if (!failed) {
                return;
            }

            await nextTick();
            firstInvalidField()?.focus();
        },
    });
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
                :processing="form.processing"
                @removed="shiftErrors"
            />

            <div
                class="flex flex-col gap-4 sm:flex-row sm:items-start sm:gap-6"
            >
                <Button
                    type="submit"
                    class="w-full sm:w-auto"
                    :disabled="form.processing || short"
                    :aria-busy="form.processing"
                    data-test="generate-button"
                >
                    <Spinner v-if="form.processing" />
                    Generate
                </Button>

                <EstimatePanel
                    :state="estimate"
                    class="sm:flex-1"
                    @retry="refreshEstimate"
                />
            </div>

            <CreditsNotice :short="short" :error="errors.credits" />
        </form>
    </div>
</template>
