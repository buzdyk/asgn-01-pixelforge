import type { App, Ref } from 'vue';
import { createApp, defineComponent, h, nextTick } from 'vue';
import { router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Estimate } from '@/components/generate/types';
import type { EstimateState } from '@/composables/useEstimate';
import Generate from './Generate.vue';

/** The stand-ins of the mocks: the shared props and the state of the live estimate. */
const stubs = vi.hoisted(() => ({
    page: undefined as
        | undefined
        | { props: { auth: { balance: string | null } } },
    estimate: undefined as undefined | Ref<EstimateState>,
    refresh: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    const actual =
        await vi.importActual<typeof import('@inertiajs/vue3')>(
            '@inertiajs/vue3',
        );

    stubs.page = vue.reactive({
        url: '/generate',
        props: {
            auth: { user: null, balance: '$0.00' },
            creditPacks: [{ key: 'usd_5', label: '$5.00' }],
            errors: {},
        },
    });

    return {
        useForm: actual.useForm,
        usePage: () => stubs.page,
        router: actual.router,
        Head: vue.defineComponent({ render: () => null }),
    };
});

vi.mock('@/composables/useEstimate', async () => {
    const vue = await import('vue');
    stubs.estimate = vue.ref<EstimateState>({ kind: 'estimating' });

    return {
        useEstimate: () => ({ state: stubs.estimate, refresh: stubs.refresh }),
    };
});

function ready(affordable: boolean): EstimateState {
    const estimate: Estimate = {
        min: '$0.06',
        max: '$0.46',
        min_exact: '$0.058256250',
        max_exact: '$0.457156250',
        source: 'fresh',
        affordable,
        parts: [],
    };

    return { kind: 'ready', estimate };
}

let app: App | undefined;

async function render(state: EstimateState): Promise<void> {
    stubs.estimate!.value = state;
    const root = document.createElement('div');
    document.body.append(root);
    app = createApp(defineComponent({ render: () => h(Generate) }));
    app.mount(root);
    await nextTick();
}

function generateButton(): HTMLButtonElement {
    return document.querySelector<HTMLButtonElement>(
        '[data-test=generate-button]',
    )!;
}

function notEnough(): HTMLElement | null {
    return document.querySelector('[data-test=not-enough-credits]');
}

/** Click Generate; the server refuses it: the balance does not cover the max. */
async function refuseForCredits(): Promise<void> {
    let options: VisitOptions | undefined;
    // No request leaves the test: the router keeps the options of the post.
    vi.spyOn(router, 'post').mockImplementation(((
        _url: string,
        _data: unknown,
        visit: VisitOptions,
    ) => {
        options = visit;
    }) as typeof router.post);

    generateButton().click();
    options!.onError?.({ credits: 'Not enough credits.' });
    await nextTick();
}

afterEach(() => {
    vi.restoreAllMocks();
    app?.unmount();
    app = undefined;
    document.body.innerHTML = '';
    stubs.page!.props.auth.balance = '$0.00';
    stubs.refresh.mockClear();
});

describe('Generate and the balance', () => {
    it('disables Generate and says why when the balance does not cover the estimate', async () => {
        await render(ready(false));

        expect(generateButton().disabled).toBe(true);
        expect(notEnough()?.getAttribute('role')).toBe('alert');
        expect(notEnough()?.textContent).toContain('Not enough credits.');
        expect(
            notEnough()?.querySelector('[data-test=buy-credits-inline-button]')
                ?.textContent,
        ).toContain('Buy credits');
        expect(
            document.querySelector('[data-test=available-balance]')
                ?.textContent,
        ).toBe('$0.00');
    });

    it('keeps Generate on when the balance covers the estimate', async () => {
        await render(ready(true));

        expect(generateButton().disabled).toBe(false);
        expect(notEnough()).toBeNull();
    });

    it('keeps Generate on when the estimate is unavailable: the submit decides', async () => {
        await render({
            kind: 'unavailable',
            reason: 'The server could not estimate the cost. Try again.',
        });

        expect(generateButton().disabled).toBe(false);
        expect(notEnough()).toBeNull();
    });

    it('asks for a new estimate when a purchase changes the balance', async () => {
        await render(ready(false));

        stubs.page!.props.auth.balance = '$5.00';
        await nextTick();

        expect(stubs.refresh).toHaveBeenCalledTimes(1);
        expect(
            document.querySelector('[data-test=available-balance]')
                ?.textContent,
        ).toBe('$5.00');
    });

    it('asks for a new estimate when the server refuses Generate for credits', async () => {
        await render(ready(true));

        await refuseForCredits();

        expect(stubs.refresh).toHaveBeenCalledTimes(1);
        expect(notEnough()?.textContent).toContain('Not enough credits.');
    });

    it('drops the refusal for credits when a new estimate is affordable', async () => {
        await render(ready(true));
        await refuseForCredits();

        stubs.estimate!.value = { kind: 'estimating' };
        await nextTick();
        expect(notEnough()).not.toBeNull();

        stubs.estimate!.value = ready(true);
        await nextTick();
        expect(notEnough()).toBeNull();
        expect(generateButton().disabled).toBe(false);
    });

    it('drops the refusal for credits when the inputs change', async () => {
        await render(ready(true));
        await refuseForCredits();

        document
            .querySelector<HTMLInputElement>(
                'input[name="quality"][value="low"]',
            )!
            .click();
        await nextTick();

        expect(notEnough()).toBeNull();
    });
});
