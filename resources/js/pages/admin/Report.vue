<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import DayTable from '@/components/admin/DayTable.vue';
import ReportFilter from '@/components/admin/ReportFilter.vue';
import type {
    ReportAmounts,
    ReportDay,
    ReportRange,
    ReportUserRow,
} from '@/components/admin/types';
import UserTable from '@/components/admin/UserTable.vue';
import Heading from '@/components/Heading.vue';

defineProps<{
    range: ReportRange;
    days: ReportDay[];
    users: ReportUserRow[];
    totals: ReportAmounts;
}>();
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
            <DayTable :days="days" :totals="totals" />
        </section>

        <section class="flex flex-col gap-3">
            <h3 class="text-base font-medium">
                Per user, {{ range.from }} to {{ range.to }}
            </h3>
            <UserTable :users="users" :totals="totals" :range="range" />
        </section>
    </div>
</template>
