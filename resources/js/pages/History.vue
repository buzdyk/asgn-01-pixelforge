<script setup lang="ts">
import { Head, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import HistoryEmpty from '@/components/history/HistoryEmpty.vue';
import HistoryPagination from '@/components/history/HistoryPagination.vue';
import HistoryRow from '@/components/history/HistoryRow.vue';
import StaleNotice from '@/components/history/StaleNotice.vue';
import type { HistoryRow as Row, Paginated } from '@/components/history/types';
import { TooltipProvider } from '@/components/ui/tooltip';

const props = defineProps<{
    generations: Paginated<Row>;
}>();

const lastUpdated = ref(new Date());
const stale = ref(false);

// A failed poll shows no error modal: the page says the status is not current and polls on (ADR 0010).
function markStale(): false {
    stale.value = true;

    return false;
}

// Stopping a poll does not cancel its request in flight, and Inertia applies a late response
// to a page with the same path whatever its query: cancel it, or page 1's rows land on ?page=2.
let cancelPoll: (() => void) | null = null;

const { start, stop } = usePoll(
    2000,
    {
        only: ['generations'],
        onCancelToken: (token) => (cancelPoll = token.cancel),
        onHttpException: markStale,
        onNetworkError: markStale,
        onSuccess: () => {
            stale.value = false;
            lastUpdated.value = new Date();
        },
    },
    { autoStart: false, mode: 'rest' },
);

const inFlight = computed(() =>
    props.generations.data.some((row) => !row.is_terminal),
);

watch(inFlight, (polling) => (polling ? start() : stop()));

onMounted(() => {
    if (inFlight.value) {
        start();
    }
});

onBeforeUnmount(() => cancelPoll?.());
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
