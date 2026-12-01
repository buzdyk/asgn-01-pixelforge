import type { App } from 'vue';
import { computed, createApp, defineComponent } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { useStatusPoll } from './useStatusPoll';

/** A stand-in for usePoll: it records the reload options and never polls. */
const poll = vi.hoisted(() => ({
    options: [] as { only?: string[] }[],
}));

vi.mock('@inertiajs/vue3', () => ({
    usePoll: (_interval: number, options: { only?: string[] }) => {
        poll.options.push(options);

        return { start: () => undefined, stop: () => undefined };
    },
}));

let app: App | undefined;

function mount(only: string[]): void {
    app = createApp(
        defineComponent({
            setup() {
                useStatusPoll(
                    only,
                    computed(() => false),
                );

                return () => null;
            },
        }),
    );
    app.mount(document.createElement('div'));
}

afterEach(() => {
    app?.unmount();
    app = undefined;
    poll.options.length = 0;
});

describe('useStatusPoll', () => {
    it('reloads the balance of the nav with the given props, so a charge shows at once', () => {
        mount(['generations']);

        expect(poll.options).toHaveLength(1);
        expect(poll.options[0]?.only).toEqual(['generations', 'auth.balance']);
    });
});
