<script setup lang="ts">
import { CircleAlert } from '@lucide/vue';
import { computed } from 'vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

const props = defineProps<{
    lastUpdated: Date;
}>();

const time = computed(() => props.lastUpdated.toLocaleTimeString());
</script>

<template>
    <Alert>
        <CircleAlert aria-hidden="true" />
        <AlertTitle>
            Status not current, last updated
            <time :datetime="lastUpdated.toISOString()">{{ time }}</time>
        </AlertTitle>
        <AlertDescription>
            We could not reach the server. We keep trying, and the statuses
            update once we get through.
        </AlertDescription>
    </Alert>
</template>
