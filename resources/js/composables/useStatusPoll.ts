import { usePoll } from '@inertiajs/vue3';
import type { ComputedRef, Ref } from 'vue';
import { onMounted, ref, watch } from 'vue';

export type UseStatusPollReturn = {
    /** True after a failed poll, until the next good one. */
    stale: Ref<boolean>;
    /** The time of the last good response. */
    lastUpdated: Ref<Date>;
};

/**
 * Reloads only the given props every 2 s while `inFlight` is true (ADR 0010), and the balance
 * of the nav, so a charge shows there with the status that it follows. A failed poll shows no
 * error modal: the page says the status is not current and polls on.
 */
export function useStatusPoll(
    only: string[],
    inFlight: ComputedRef<boolean>,
): UseStatusPollReturn {
    const lastUpdated = ref(new Date());
    const stale = ref(false);

    function markStale(): false {
        stale.value = true;

        return false;
    }

    const { start, stop } = usePoll(
        2000,
        {
            only: [...only, 'auth.balance'],
            onHttpException: markStale,
            onNetworkError: markStale,
            onSuccess: () => {
                stale.value = false;
                lastUpdated.value = new Date();
            },
        },
        { autoStart: false, mode: 'rest' },
    );

    watch(inFlight, (polling) => (polling ? start() : stop()));

    onMounted(() => {
        if (inFlight.value) {
            start();
        }
    });

    return { stale, lastUpdated };
}
