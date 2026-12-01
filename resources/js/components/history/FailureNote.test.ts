import type { App } from 'vue';
import { createApp, defineComponent, h, nextTick } from 'vue';
import { router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import FailureNote from './FailureNote.vue';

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

async function render(): Promise<void> {
    posts = [];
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
            render: () =>
                h(FailureNote, {
                    generationId: 'gen-1',
                    failure: {
                        message: 'The provider failed.',
                        note: 'You were not charged.',
                        can_retry: true,
                        retry_estimate: null,
                    },
                }),
        }),
    );
    app.mount(root);
    await nextTick();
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
