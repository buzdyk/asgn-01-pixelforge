<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { AlertCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import DayTable from '@/components/admin/DayTable.vue';
import ReportFilter from '@/components/admin/ReportFilter.vue';
import type {
    ReportAmounts,
    ReportDay,
    ReportRange,
    ReportUserRow,
    UsageComparison,
} from '@/components/admin/types';
import UserTable from '@/components/admin/UserTable.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    range: ReportRange;
    days: ReportDay[];
    users: ReportUserRow[];
    totals: ReportAmounts;
    // Deferred: it loads after the page, from GET /v1/usage of Pixelforge.
    usageComparison?: UsageComparison;
}>();

const reloading = ref(false);

const loading = computed(
    () => props.usageComparison === undefined || reloading.value,
);

const error = computed(() =>
    !loading.value && props.usageComparison && 'error' in props.usageComparison
        ? props.usageComparison.error
        : null,
);

// Reloads only the comparison: the rest of the report stays as it is.
function retry(): void {
    router.reload({
        only: ['usageComparison'],
        onStart: () => (reloading.value = true),
        onFinish: () => (reloading.value = false),
    });
}
</script>

<template>
    <Head title="Report" />

    <div class="flex min-w-0 flex-1 flex-col gap-6 p-4">
        <Heading
            title="Charges and profit"
            description="What users were charged for their succeeded generations, what Pixelforge charged us for them, and the difference. A day is the UTC date on which Pixelforge completed the generation. Amounts are exact."
        />

        <ReportFilter :range="range" />

        <section class="flex flex-col gap-3">
            <h3 class="text-base font-medium">
                Per day, {{ range.from }} to {{ range.to }}
            </h3>
            <p class="text-sm text-muted-foreground">
                The Pixelforge column shows the generations and the cost that
                Pixelforge reports for each day, and whether they match ours.
            </p>
            <p
                role="status"
                class="flex min-h-5 items-center gap-2 text-sm text-muted-foreground"
            >
                <template v-if="loading">
                    <Spinner />
                    Loading Pixelforge's usage…
                </template>
            </p>
            <Alert v-if="error" variant="destructive">
                <AlertCircle class="size-4" />
                <AlertDescription
                    class="flex flex-wrap items-center justify-between gap-3"
                >
                    <span>{{ error }}</span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="retry"
                    >
                        Try again
                    </Button>
                </AlertDescription>
            </Alert>
            <DayTable
                :days="days"
                :totals="totals"
                :comparison="usageComparison"
                :reloading="reloading"
            />
        </section>

        <section class="flex flex-col gap-3">
            <h3 class="text-base font-medium">
                Per user, {{ range.from }} to {{ range.to }}
            </h3>
            <UserTable :users="users" :totals="totals" :range="range" />
        </section>
    </div>
</template>
