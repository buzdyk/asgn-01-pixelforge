import type { App } from 'vue';
import { createApp, defineComponent, h, nextTick, reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import FailureNote from './FailureNote.vue';
import type { HistoryRow } from './types';

type Failure = NonNullable<HistoryRow['failure']>;

/** The cost of Try again, as the server sends it. */
const estimate: NonNullable<Failure['retry_estimate']> = {
    min: '$0.05',
    max: '$0.20',
    min_exact: '$0.05',
    max_exact: '$0.20',
    source: 'fresh',
};

/** The stand-in of the shared props. */
const stubs = vi.hoisted(() => ({
    page: undefined as
        | undefined
        | { props: { auth: { balance: string | null } } },
}));

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    const actual =
        await vi.importActual<typeof import('@inertiajs/vue3')>(
            '@inertiajs/vue3',
        );

    stubs.page = vue.reactive({
        url: '/generations/1',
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
    };
});

let app: App | undefined;
let posts: VisitOptions[] = [];

let failure: Failure;

async function render(
    overrides: Partial<
        Pick<Failure, 'retry_estimate' | 'retry_affordable'>
    > = {},
): Promise<void> {
    posts = [];
    // Reactive, so a test can change the flag as a reload of the props does.
    failure = reactive({
        message: 'The provider failed.',
        note: 'You were not charged.',
        can_retry: true,
        retry_estimate: null,
        retry_affordable: null,
        ...overrides,
    }) as Failure;
    // No request leaves the test: the router keeps the options of each post.
    vi.spyOn(router, 'post').mockImplementation(((
        _url: string,
        _data: unknown,
        options: VisitOptions,
    ) => {
        posts.push(options);
    }) as typeof router.post);

    const root = document.createElement('div');
    document.body.append(root);
    app = createApp(
        defineComponent({
            // The cost of Try again has a tooltip; the app layout provides it.
            render: () =>
                h(TooltipProvider, null, () =>
                    h(FailureNote, {
                        generationId: 'gen-1',
                        failure,
                    }),
                ),
        }),
    );
    app.mount(root);
    await nextTick();
}

function button(): HTMLButtonElement {
    return document.querySelector<HTMLButtonElement>(
        '[data-test=retry-button]',
    )!;
}

function notEnough(): HTMLElement | null {
    return document.querySelector('[data-test=not-enough-credits]');
}

afterEach(() => {
    app?.unmount();
    app = undefined;
    vi.restoreAllMocks();
    document.body.innerHTML = '';
    stubs.page!.props.auth.balance = '$0.00';
});

describe('FailureNote and the balance', () => {
    it('drops the refusal of Try again when a purchase changes the balance', async () => {
        await render();

        document
            .querySelector<HTMLButtonElement>('[data-test=retry-button]')!
            .click();
        expect(posts).toHaveLength(1);
        posts[0]!.onError?.({ credits: 'Not enough credits.' });
        await nextTick();

        expect(notEnough()?.textContent).toContain('Not enough credits.');

        stubs.page!.props.auth.balance = '$5.00';
        await nextTick();

        expect(notEnough()).toBeNull();
    });

    it('keeps the scroll on a refusal of Try again, not on the redirect of a success', async () => {
        await render();

        document
            .querySelector<HTMLButtonElement>('[data-test=retry-button]')!
            .click();
        expect(posts).toHaveLength(1);

        const preserve = posts[0]!.preserveScroll;
        const resolve = (errors: Record<string, string>): boolean =>
            typeof preserve === 'function'
                ? preserve({ props: { errors } } as never)
                : preserve === 'errors'
                  ? Object.keys(errors).length > 0
                  : Boolean(preserve);

        expect(resolve({ credits: 'Not enough credits.' })).toBe(true);
        expect(resolve({})).toBe(false);
    });
});

describe('FailureNote before the click', () => {
    it('is off and says why when the balance does not cover the max', async () => {
        await render({ retry_estimate: estimate, retry_affordable: false });

        expect(button().disabled).toBe(true);
        expect(notEnough()?.getAttribute('role')).toBe('alert');
        expect(notEnough()?.textContent).toContain('Not enough credits.');
        expect(
            document.querySelector('[data-test=buy-credits-inline-button]'),
        ).not.toBeNull();

        button().click();
        expect(posts).toHaveLength(0);
    });

    it('is on with no notice when the balance covers the max', async () => {
        await render({ retry_estimate: estimate, retry_affordable: true });

        expect(button().disabled).toBe(false);
        expect(document.querySelector('[data-test=credits-notice]')).toBeNull();

        button().click();
        expect(posts).toHaveLength(1);
    });

    it('is on with no estimate: the submit decides', async () => {
        await render({ retry_estimate: null, retry_affordable: false });

        expect(button().disabled).toBe(false);
        expect(document.querySelector('[data-test=credits-notice]')).toBeNull();

        button().click();
        expect(posts).toHaveLength(1);
    });

    it('follows the flag when the props change', async () => {
        await render({ retry_estimate: estimate, retry_affordable: false });
        expect(button().disabled).toBe(true);

        failure.retry_affordable = true;
        await nextTick();

        expect(button().disabled).toBe(false);
        expect(notEnough()).toBeNull();

        failure.retry_affordable = false;
        await nextTick();

        expect(button().disabled).toBe(true);
        expect(notEnough()).not.toBeNull();
    });
});
