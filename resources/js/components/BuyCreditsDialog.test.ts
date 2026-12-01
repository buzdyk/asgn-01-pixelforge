import type { App } from 'vue';
import { createApp, defineComponent, h, nextTick } from 'vue';
import { router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import BuyCreditsDialog from './BuyCreditsDialog.vue';

const packs = [
    { key: 'usd_5', label: '$5.00' },
    { key: 'usd_10', label: '$10.00' },
    { key: 'usd_25', label: '$25.00' },
];

type Post = {
    url: string;
    data: Record<string, unknown>;
    options: VisitOptions;
};

let app: App | undefined;
let posts: Post[] = [];

async function render(): Promise<void> {
    posts = [];
    // No request leaves the test: the router keeps each post for the test to finish.
    vi.spyOn(router, 'post').mockImplementation(((
        url: string,
        data: Record<string, unknown>,
        options: VisitOptions,
    ) => {
        posts.push({ url, data, options });
    }) as typeof router.post);

    const root = document.createElement('div');
    document.body.append(root);
    app = createApp(
        defineComponent({ render: () => h(BuyCreditsDialog, { packs }) }),
    );
    app.mount(root);
    await nextTick();
}

async function openDialog(): Promise<void> {
    document
        .querySelector<HTMLButtonElement>('[data-test=buy-credits-button]')!
        .click();
    await nextTick();
    await nextTick();
}

function packButton(key: string): HTMLButtonElement {
    return document.querySelector<HTMLButtonElement>(
        `[data-test=buy-pack-${key}]`,
    )!;
}

afterEach(() => {
    app?.unmount();
    app = undefined;
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('BuyCreditsDialog', () => {
    it('lists the packs with their prices as a free test purchase', async () => {
        await render();
        await openDialog();

        const dialog = document.querySelector(
            '[data-test=buy-credits-dialog]',
        )!;
        expect(dialog.textContent).toContain('no real payment');
        expect(packs.map(({ key }) => packButton(key).textContent)).toEqual(
            packs.map(({ label }) =>
                expect.stringMatching(
                    new RegExp(`Add \\${label}\\s*Free, no real payment`),
                ),
            ),
        );
    });

    it('posts the pack and a uuid token, and disables the packs while in flight', async () => {
        await render();
        await openDialog();

        packButton('usd_10').click();
        await nextTick();

        expect(posts).toHaveLength(1);
        expect(posts[0]!.url).toBe('/credits/purchases');
        expect(posts[0]!.data.pack).toBe('usd_10');
        expect(posts[0]!.data.idempotency_key).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
        );

        posts[0]!.options.onStart?.({} as never);
        await nextTick();

        expect(packs.map(({ key }) => packButton(key).disabled)).toEqual([
            true,
            true,
            true,
        ]);
    });

    it('sends nothing on a second click in flight, before the buttons render disabled', async () => {
        await render();
        await openDialog();

        packButton('usd_10').click();
        await nextTick();
        posts[0]!.options.onStart?.({} as never);
        // No nextTick: the buttons are not disabled yet, so only the guard of buy() stops it.
        expect(packButton('usd_25').disabled).toBe(false);
        packButton('usd_25').click();

        expect(posts).toHaveLength(1);
    });

    it('gets a new token each time it opens', async () => {
        await render();
        await openDialog();
        packButton('usd_5').click();
        // Close with Escape, then open again.
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await nextTick();
        await nextTick();
        await openDialog();
        packButton('usd_5').click();

        expect(posts).toHaveLength(2);
        expect(posts[1]!.data.idempotency_key).not.toBe(
            posts[0]!.data.idempotency_key,
        );
    });
});
