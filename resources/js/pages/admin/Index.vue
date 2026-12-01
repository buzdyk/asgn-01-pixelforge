<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { report } from '@/routes/admin';
</script>

<template>
    <Head title="Admin" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <Heading
            title="Admin"
            description="Pages for operators. Only admins see them."
        />

        <ul class="flex flex-col gap-2 text-sm">
            <li>
                <Link
                    :href="report()"
                    class="font-medium underline underline-offset-4"
                >
                    Charges and profit
                </Link>
                <span class="text-muted-foreground">
                    : what users were charged, what Pixelforge charged us, and
                    the profit, per day and per user.
                </span>
            </li>
        </ul>
    </div>
</template>
