<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AmountCells from '@/components/admin/AmountCells.vue';
import AmountHeads from '@/components/admin/AmountHeads.vue';
import ReportTable from '@/components/admin/ReportTable.vue';
import type {
    ReportAmounts,
    ReportRange,
    ReportUserRow,
} from '@/components/admin/types';
import { Badge } from '@/components/ui/badge';
import { user as reportUser } from '@/routes/admin/report';

defineProps<{
    users: ReportUserRow[];
    totals: ReportAmounts;
    range: ReportRange;
}>();
</script>

<template>
    <p
        v-if="users.length === 0"
        class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
    >
        No user was charged in this range. A user shows up here after one of
        their generations succeeds.
    </p>
    <ReportTable v-else caption="Charges per user">
        <template #head>
            <tr>
                <th scope="col" class="px-3 py-2 font-medium">User</th>
                <AmountHeads />
            </tr>
        </template>
        <tr v-for="row in users" :key="row.id">
            <th scope="row" class="min-w-56 px-3 py-2 text-left font-normal">
                <Link
                    :href="reportUser.url(row.id, { query: range })"
                    class="font-medium underline-offset-4 hover:underline"
                >
                    {{ row.name }}
                </Link>
                <Badge v-if="row.anonymized" variant="outline" class="ml-2">
                    Deleted account
                </Badge>
                <span class="block text-muted-foreground">
                    #{{ row.id }} · {{ row.email }}
                </span>
            </th>
            <AmountCells :amounts="row" />
        </tr>
        <template #foot>
            <tr>
                <th scope="row" class="px-3 py-2 text-left">Total</th>
                <AmountCells :amounts="totals" />
            </tr>
        </template>
    </ReportTable>
</template>
