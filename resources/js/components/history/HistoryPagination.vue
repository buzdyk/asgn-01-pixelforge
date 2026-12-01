<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import type { Paginated } from '@/components/history/types';
import { Button } from '@/components/ui/button';

const { label = 'Pages of the history' } = defineProps<{
    links: Paginated<unknown>['links'];
    meta: Paginated<unknown>['meta'];
    label?: string;
}>();
</script>

<template>
    <nav
        v-if="meta.last_page > 1"
        :aria-label="label"
        class="flex items-center justify-between gap-2"
    >
        <Button v-if="links.prev" variant="outline" size="sm" as-child>
            <Link :href="links.prev" preserve-scroll rel="prev">
                <ChevronLeft aria-hidden="true" />Previous
            </Link>
        </Button>
        <span v-else />

        <p class="text-sm text-muted-foreground">
            Page {{ meta.current_page }} of {{ meta.last_page }}
        </p>

        <Button v-if="links.next" variant="outline" size="sm" as-child>
            <Link :href="links.next" preserve-scroll rel="next">
                Next<ChevronRight aria-hidden="true" />
            </Link>
        </Button>
        <span v-else />
    </nav>
</template>
