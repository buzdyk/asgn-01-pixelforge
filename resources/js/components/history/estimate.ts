import type { HistoryRow } from '@/components/history/types';

/** The estimate as one string: one amount, or a range of the two the server sent. */
export function estimateText(estimate: HistoryRow['estimate']): string {
    return estimate.min === estimate.max
        ? estimate.min
        : `${estimate.min} – ${estimate.max}`;
}

/** The exact estimate range, for the tooltip. */
export function estimateExact(estimate: HistoryRow['estimate']): string {
    return `${estimate.min_exact} – ${estimate.max_exact}`;
}
