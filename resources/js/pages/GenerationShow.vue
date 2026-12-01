<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import GenerationCost from '@/components/generation/GenerationCost.vue';
import GenerationDetails from '@/components/generation/GenerationDetails.vue';
import GenerationImage from '@/components/generation/GenerationImage.vue';
import GenerationTimeline from '@/components/generation/GenerationTimeline.vue';
import type { GenerationDetail } from '@/components/generation/types';
import FailureNote from '@/components/history/FailureNote.vue';
import StaleNotice from '@/components/history/StaleNotice.vue';
import StatusBadge from '@/components/history/StatusBadge.vue';
import { TooltipProvider } from '@/components/ui/tooltip';
import { useStatusPoll } from '@/composables/useStatusPoll';
import { history } from '@/routes';

const props = defineProps<{
    generation: GenerationDetail;
}>();

const inFlight = computed(() => !props.generation.is_terminal);

const { stale, lastUpdated } = useStatusPoll(['generation'], inFlight);
</script>

<template>
    <Head title="Generation" />

    <TooltipProvider>
        <div class="flex flex-1 flex-col gap-4 p-4">
            <Link
                :href="history()"
                class="inline-flex w-fit items-center gap-1 rounded-sm text-sm text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                <ChevronLeft class="size-4" aria-hidden="true" />History
            </Link>

            <Heading
                title="Generation"
                description="The image, what you asked for, and what it cost."
            />

            <StaleNotice v-if="stale" :last-updated="lastUpdated" />

            <div
                class="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:items-start"
            >
                <GenerationImage
                    :url="generation.image.url"
                    :expired="generation.image.expired"
                    :alt="generation.prompt"
                    :size="generation.size"
                    :is-terminal="generation.is_terminal"
                />

                <div class="flex min-w-0 flex-col gap-6">
                    <section class="flex flex-col gap-3">
                        <!-- A terminal status never changes, so only an in-flight one goes stale. -->
                        <StatusBadge
                            :status="generation.status"
                            :waiting-for-slot="generation.waiting_for_slot"
                            :stale="stale && !generation.is_terminal"
                            :failure="generation.failure"
                        />
                        <FailureNote
                            v-if="generation.failure"
                            :generation-id="generation.id"
                            :failure="generation.failure"
                        />
                        <GenerationDetails :generation="generation" />
                    </section>

                    <section class="flex flex-col gap-2">
                        <h3 class="text-base font-medium">Cost</h3>
                        <GenerationCost :generation="generation" />
                    </section>

                    <section class="flex flex-col gap-2">
                        <h3 class="text-base font-medium">Timeline</h3>
                        <GenerationTimeline :generation="generation" />
                    </section>
                </div>
            </div>
        </div>
    </TooltipProvider>
</template>
