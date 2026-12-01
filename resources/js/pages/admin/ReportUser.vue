<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft, CircleAlert } from '@lucide/vue';
import { computed } from 'vue';
import ChargeTable from '@/components/admin/ChargeTable.vue';
import type {
    ReportAmounts,
    ReportCharge,
    ReportRange,
    ReportUserInfo,
} from '@/components/admin/types';
import Heading from '@/components/Heading.vue';
import HistoryPagination from '@/components/history/HistoryPagination.vue';
import type { Paginated } from '@/components/history/types';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { report } from '@/routes/admin';

defineProps<{
    range: ReportRange;
    user: ReportUserInfo;
    totals: ReportAmounts;
    charges: Paginated<ReportCharge>;
}>();

// A bad range in the link redirects here with no query and the errors in the
// session: the page says so, above the charges of the default range.
const page = usePage();
// With an error on both dates, each names its date: both can carry the same
// message. A single error stays as the server wrote it, since the errors of
// the whole range (order, length) are filed under the start date.
const rangeErrors = computed((): { field: string; message: string }[] => {
    const errors = (
        [
            ['from', 'Start date'],
            ['to', 'End date'],
        ] as const
    ).flatMap(([field, label]) => {
        const error = page.props.errors[field];

        return typeof error === 'string' && error !== ''
            ? [{ field, label, error }]
            : [];
    });

    return errors.map(({ field, label, error }) => ({
        field,
        message: errors.length > 1 ? `${label}: ${error}` : error,
    }));
});
</script>

<template>
    <Head :title="`Report: ${user.name}`" />

    <div class="flex min-w-0 flex-1 flex-col gap-6 p-4">
        <Link
            :href="report.url({ query: range })"
            class="flex w-fit items-center gap-1 text-sm text-muted-foreground underline-offset-4 hover:underline"
        >
            <ChevronLeft class="size-4" aria-hidden="true" />Back to the report
        </Link>

        <div class="flex flex-col gap-1">
            <Heading
                :title="user.name"
                :description="`Charged generations from ${range.from} to ${range.to} (UTC days of completion), newest first. Amounts are exact.`"
            />
            <p class="-mt-6 flex flex-wrap items-center gap-2 text-sm">
                <span class="text-muted-foreground">
                    #{{ user.id }} · {{ user.email }}
                </span>
                <Badge v-if="user.anonymized" variant="outline">
                    Deleted account
                </Badge>
            </p>
        </div>

        <Alert v-if="rangeErrors.length > 0" variant="destructive">
            <CircleAlert aria-hidden="true" />
            <AlertTitle>The range of the link cannot be shown</AlertTitle>
            <AlertDescription>
                <p v-for="error in rangeErrors" :key="error.field">
                    {{ error.message }}
                </p>
                <p>
                    Below are the charges of the default range instead.
                    <Link
                        :href="report.url()"
                        class="underline underline-offset-4"
                        >Pick another range on the report</Link
                    >.
                </p>
            </AlertDescription>
        </Alert>

        <ChargeTable :charges="charges.data" :totals="totals" />

        <HistoryPagination
            :links="charges.links"
            :meta="charges.meta"
            label="Pages of the charges"
        />
    </div>
</template>
