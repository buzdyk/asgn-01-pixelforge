<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { login, register } from '@/routes';
</script>

<template>
    <div
        class="flex min-h-svh flex-col items-center justify-center bg-background p-6 text-foreground md:p-10"
    >
        <main
            class="flex w-full max-w-md flex-col items-center gap-6 text-center"
        >
            <AppLogoIcon class="size-12 fill-current" aria-hidden="true" />
            <h1 class="text-3xl font-semibold tracking-tight">PromptEdit</h1>
            <p class="text-base text-muted-foreground">
                Generate images, see the cost before you submit, and pay only
                for what succeeds.
            </p>
            <nav class="flex gap-3">
                <Button variant="outline" as-child>
                    <Link :href="login()">Log in</Link>
                </Button>
                <Button as-child>
                    <Link :href="register()">Register</Link>
                </Button>
            </nav>
        </main>
    </div>
</template>
