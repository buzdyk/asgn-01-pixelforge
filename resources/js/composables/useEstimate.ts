import { useHttp } from '@inertiajs/vue3';
import type { Ref } from 'vue';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import EstimateController from '@/actions/App/Http/Controllers/EstimateController';
import type { Estimate, EstimateInput } from '@/components/generate/types';

/** The wait after the last edit before the form asks for a new estimate. */
export const ESTIMATE_DEBOUNCE_MS = 300;

export type EstimateState =
    | { kind: 'estimating' }
    | { kind: 'ready'; estimate: Estimate }
    | { kind: 'unavailable'; reason: string };

export type UseEstimateReturn = {
    state: Ref<EstimateState>;
    /** Ask again now, with no debounce: the retry of an unavailable estimate. */
    refresh: () => void;
};

/**
 * The live estimate of the Generate form (ASGN-27). The server computes it: the browser has no
 * copy of the price math and shows only the strings that the server formatted (ADR 0002, 0004).
 * One request after each pause of 300 ms in the edits; a newer request cancels the one in flight,
 * and an old answer never replaces a newer one.
 */
export function useEstimate(input: () => EstimateInput): UseEstimateReturn {
    const state = ref<EstimateState>({ kind: 'estimating' });
    const http = useHttp<EstimateInput, Estimate>(input());

    let timer: ReturnType<typeof setTimeout> | undefined;
    // The id of the newest request: a callback of an older one does nothing.
    let latest = 0;

    function unavailable(id: number, reason: string): void {
        if (id === latest) {
            state.value = { kind: 'unavailable', reason };
        }
    }

    function request(): void {
        clearTimeout(timer);
        http.cancel();

        const id = ++latest;
        const data = input();

        http.prompt = data.prompt;
        http.size = data.size;
        http.quality = data.quality;
        http.reference_image_count = data.reference_image_count;
        state.value = { kind: 'estimating' };

        http.submit(EstimateController(), {
            onSuccess: (estimate) => {
                if (id === latest) {
                    state.value = { kind: 'ready', estimate };
                }
            },
            onError: (errors) => {
                unavailable(
                    id,
                    Object.values(errors)[0] ??
                        'The form has a value that cannot be estimated.',
                );
            },
            onHttpException: (response) => {
                unavailable(
                    id,
                    response.status === 429
                        ? 'Too many estimates in a short time. Wait a minute, then try again.'
                        : 'The server could not estimate the cost. Try again.',
                );

                return false;
            },
            onNetworkError: () => {
                unavailable(
                    id,
                    'We could not reach the server. Check your connection, then try again.',
                );

                return false;
            },
        }).catch(() => {
            // A cancel, an HTTP error or a network error: the callbacks above set the state.
        });
    }

    // Separate scalar getters: a new array of reference URLs with the same count is no change.
    watch(
        [
            () => input().prompt,
            () => input().size,
            () => input().quality,
            () => input().reference_image_count,
        ],
        () => {
            // Drop the old range and any answer in flight at once; only the request waits.
            clearTimeout(timer);
            latest++;
            http.cancel();
            state.value = { kind: 'estimating' };
            timer = setTimeout(request, ESTIMATE_DEBOUNCE_MS);
        },
    );

    onMounted(request);

    onBeforeUnmount(() => {
        clearTimeout(timer);
        latest++;
        http.cancel();
    });

    return { state, refresh: request };
}
