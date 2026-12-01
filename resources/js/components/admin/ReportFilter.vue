<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { ReportRange } from '@/components/admin/types';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { report } from '@/routes/admin';

const props = defineProps<{
    range: ReportRange;
}>();

// The form keeps what the admin typed: after a validation error the server
// shows the default range, and the state of the form stays.
const form = useForm({ from: props.range.from, to: props.range.to });

// A bad link loaded in a new tab (not a submit of this form) redirects here
// with the errors in the session: show them next to their fields too.
const { from: fromError, to: toError } = usePage().props.errors;

if (fromError) {
    form.setError('from', fromError);
}

if (toError) {
    form.setError('to', toError);
}

// The fields show the default range, not the dates of the link: say so. A
// submit keeps what the admin typed, so the sentence goes away with it.
const showsDefaultRange = ref(Boolean(fromError || toError));

function submit(): void {
    showsDefaultRange.value = false;
    form.get(report.url(), { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <form
            class="flex flex-col gap-3 sm:flex-row sm:items-start"
            @submit.prevent="submit"
        >
            <div class="grid gap-1.5">
                <Label for="report-from">From (UTC date)</Label>
                <Input
                    id="report-from"
                    v-model="form.from"
                    type="date"
                    class="sm:w-44"
                    :aria-invalid="form.errors.from ? true : undefined"
                    aria-describedby="report-range-hint"
                />
                <InputError :message="form.errors.from" />
            </div>
            <div class="grid gap-1.5">
                <Label for="report-to">To (UTC date)</Label>
                <Input
                    id="report-to"
                    v-model="form.to"
                    type="date"
                    class="sm:w-44"
                    :aria-invalid="form.errors.to ? true : undefined"
                    aria-describedby="report-range-hint"
                />
                <InputError :message="form.errors.to" />
            </div>
            <Button type="submit" class="sm:mt-6" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                Show report
            </Button>
            <p
                id="report-range-hint"
                class="text-sm text-muted-foreground sm:mt-8"
            >
                Both days are included. At most 366 days.
            </p>
        </form>
        <p v-if="showsDefaultRange" class="text-sm">
            The range of the link cannot be shown. Below is the default range
            instead.
        </p>
    </div>
</template>
