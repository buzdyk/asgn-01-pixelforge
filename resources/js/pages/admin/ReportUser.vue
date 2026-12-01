<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft } from '@lucide/vue';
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
import { Badge } from '@/components/ui/badge';
import { report } from '@/routes/admin';

defineProps<{
    range: ReportRange;
    user: ReportUserInfo;
    totals: ReportAmounts;
    charges: Paginated<ReportCharge>;
}>();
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

        <ChargeTable :charges="charges.data" :totals="totals" />

        <HistoryPagination
            :links="charges.links"
            :meta="charges.meta"
            label="Pages of the charges"
        />
    </div>
</template>
