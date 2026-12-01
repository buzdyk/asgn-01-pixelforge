import type { Estimate } from '@/components/generate/types';

/** One row of the History page, as HistoryRowResource sends it. */
export type HistoryRow = {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    status:
        | 'pending'
        | 'queued'
        | 'processing'
        | 'succeeded'
        | 'failed'
        | 'rejected';
    is_terminal: boolean;
    waiting_for_slot: boolean;
    image: { url: string | null; expired: boolean };
    estimate: {
        min: string;
        max: string;
        min_exact: string;
        max_exact: string;
    };
    charge: {
        kind: 'charged' | 'free';
        amount: string;
        exact: string;
    } | null;
    /**
     * The message of the error code of a failed or rejected row, else null. can_retry: failed
     * with internal_error, and no "Try again" copy yet. retry_estimate: the estimate of the copy
     * at the cached prices, the cost of "Try again", with the source of the prices; null when the
     * row cannot retry.
     */
    failure: {
        message: string;
        note: 'You were not charged.';
        can_retry: boolean;
        retry_estimate: {
            min: string;
            max: string;
            min_exact: string;
            max_exact: string;
            source: Estimate['source'];
        } | null;
    } | null;
    created_at: string;
};

/** A length-aware paginator of API resources, as the server sends it. */
export type Paginated<T> = {
    data: T[];
    links: {
        first: string | null;
        last: string | null;
        prev: string | null;
        next: string | null;
    };
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
};
