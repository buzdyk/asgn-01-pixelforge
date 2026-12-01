<script setup lang="ts">
import type { BreakdownLine, TokenType } from '@/components/generation/types';
import ExactAmount from '@/components/ExactAmount.vue';

defineProps<{
    lines: BreakdownLine[];
    /** The charge, as the server formatted it. */
    total: string;
    totalExact: string;
}>();

const labels: Record<TokenType, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Reasoning',
};

const count = new Intl.NumberFormat();
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <caption class="pb-2 text-left text-xs text-muted-foreground">
                What made up the charge: the tokens of each type times your
                rate. Hover, focus or tap an amount for its exact value.
            </caption>
            <thead>
                <tr class="border-b text-left text-muted-foreground">
                    <th scope="col" class="py-1.5 pr-2 font-normal">Tokens</th>
                    <th scope="col" class="px-2 py-1.5 text-right font-normal">
                        Count
                    </th>
                    <th scope="col" class="px-2 py-1.5 text-right font-normal">
                        Rate per 1M
                    </th>
                    <th scope="col" class="py-1.5 pl-2 text-right font-normal">
                        Amount
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="line in lines" :key="line.type" class="border-b">
                    <th scope="row" class="py-1.5 pr-2 text-left font-normal">
                        {{ labels[line.type] }}
                    </th>
                    <td class="px-2 py-1.5 text-right tabular-nums">
                        {{ count.format(line.tokens) }}
                    </td>
                    <td class="px-2 py-1.5 text-right tabular-nums">
                        {{ line.rate }}
                    </td>
                    <td class="py-1.5 pl-2 text-right tabular-nums">
                        <ExactAmount
                            :amount="line.amount"
                            :exact="line.exact"
                        />
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="font-medium">
                    <th scope="row" colspan="3" class="py-1.5 pr-2 text-left">
                        Charged
                    </th>
                    <td class="py-1.5 pl-2 text-right tabular-nums">
                        <ExactAmount :amount="total" :exact="totalExact" />
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
