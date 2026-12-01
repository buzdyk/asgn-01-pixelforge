<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { purchase } from '@/routes/credits';
import type { CreditPack } from '@/types';

defineProps<{
    packs: CreditPack[];
    /** A full-width label at every size, for a "Not enough credits" note; the header keeps an icon below sm. */
    inline?: boolean;
}>();

const open = ref(false);

const form = useForm({
    pack: '',
    idempotency_key: '',
});

// Both fields are set by the dialog, not typed by the user: one message for either.
const error = computed(() => form.errors.pack ?? form.errors.idempotency_key);

// Each opening is a new purchase: a new token, so a double click or a resend in this opening
// buys once (the unique index of ADR 0011), and the next opening can buy again.
function onOpenChange(value: boolean): void {
    // The request in flight owns the token: the dialog stays until it ends.
    if (!value && form.processing) {
        return;
    }

    if (value) {
        form.reset();
        form.clearErrors();
        form.idempotency_key = crypto.randomUUID();
    }

    open.value = value;
}

function buy(key: string): void {
    // A second click can land before Vue renders the buttons disabled.
    if (form.processing) {
        return;
    }

    form.pack = key;
    form.submit(purchase(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogTrigger :as-child="true">
            <!-- type="button": the Generate form holds one, and a click must not submit it. -->
            <Button
                type="button"
                variant="outline"
                size="sm"
                :class="
                    inline
                        ? 'whitespace-nowrap'
                        : 'size-8 whitespace-nowrap sm:w-auto sm:px-2.5'
                "
                :data-test="
                    inline ? 'buy-credits-inline-button' : 'buy-credits-button'
                "
            >
                <Plus class="h-4 w-4" aria-hidden="true" />
                <span :class="inline ? undefined : 'sr-only sm:not-sr-only'"
                    >Buy credits</span
                >
            </Button>
        </DialogTrigger>
        <DialogContent class="sm:max-w-md" data-test="buy-credits-dialog">
            <DialogHeader>
                <DialogTitle>Buy credits</DialogTitle>
                <DialogDescription>
                    A test purchase: no real payment. The pack adds its amount
                    to your balance at once.
                </DialogDescription>
            </DialogHeader>

            <ul class="grid gap-2 sm:grid-cols-3" :aria-busy="form.processing">
                <li v-for="pack in packs" :key="pack.key">
                    <Button
                        type="button"
                        variant="outline"
                        class="h-auto w-full flex-col gap-0.5 py-3"
                        :disabled="form.processing"
                        :data-test="`buy-pack-${pack.key}`"
                        @click="buy(pack.key)"
                    >
                        <span
                            class="flex items-center gap-1.5 text-base font-semibold tabular-nums"
                        >
                            <Spinner
                                v-if="form.processing && form.pack === pack.key"
                            />
                            Add {{ pack.label }}
                        </span>
                        <span class="text-xs font-normal text-muted-foreground"
                            >Free, no real payment</span
                        >
                    </Button>
                </li>
            </ul>

            <p role="status" class="sr-only">
                {{ form.processing ? 'Adding credits…' : '' }}
            </p>
            <p
                v-if="error"
                role="alert"
                class="text-sm text-red-600 dark:text-red-400"
            >
                {{ error }}
            </p>
        </DialogContent>
    </Dialog>
</template>
