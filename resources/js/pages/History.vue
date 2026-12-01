<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import HistoryEmpty from '@/components/history/HistoryEmpty.vue';
import HistoryPagination from '@/components/history/HistoryPagination.vue';
import HistoryRow from '@/components/history/HistoryRow.vue';
import StaleNotice from '@/components/history/StaleNotice.vue';
import type { HistoryRow as Row, Paginated } from '@/components/history/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { useStatusPoll } from '@/composables/useStatusPoll';

const props = defineProps<{
    generations: Paginated<Row>;
}>();

const inFlight = computed(() =>
    props.generations.data.some((row) => !row.is_terminal),
);

const { stale, lastUpdated } = useStatusPoll(['generations'], inFlight);
</script>

<template>
    <Head title="History" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <Heading
            title="History"
            description="Your past generations, their status, and what each one cost."
        />

        <StaleNotice v-if="stale" :last-updated="lastUpdated" />

        <HistoryEmpty v-if="generations.data.length === 0" />

        <TooltipProvider v-else>
            <ul class="flex flex-col gap-3">
                <HistoryRow
                    v-for="row in generations.data"
                    :key="row.id"
                    :row="row"
                    :stale="stale"
                />
            </ul>
        </TooltipProvider>

        <HistoryPagination
            :links="generations.links"
            :meta="generations.meta"
        />
    </div>
</template>
