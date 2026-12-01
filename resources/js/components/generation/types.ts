import type { HistoryRow } from '@/components/history/types';

export type TokenType =
    | 'input_text_tokens'
    | 'input_image_tokens'
    | 'output_tokens'
    | 'reasoning_tokens';

/** One line of the charge: tokens × the user rate. Money is a string the server formatted. */
export type BreakdownLine = {
    type: TokenType;
    /** A count of tokens, not money. */
    tokens: number;
    /** The user rate per 1M tokens. */
    rate: string;
    amount: string;
    exact: string;
};

/** One generation of the detail page, as GenerationDetailResource sends it. */
export type GenerationDetail = HistoryRow & {
    reference_images: string[];
    timeline: {
        created_at: string;
        queued_at: string | null;
        started_at: string | null;
        completed_at: string | null;
        rejected_at: string | null;
    };
    breakdown: { lines: BreakdownLine[] } | null;
};
