import type { App } from 'vue';
import { createApp, defineComponent, h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import AppHeader from './AppHeader.vue';

/** The page of the stand-in usePage: the props that HandleInertiaRequests shares. */
const page = vi.hoisted(() => ({
    url: '/generate',
    props: {
        name: 'Pixelforge',
        auth: {
            user: {
                id: 1,
                name: 'Ada Lovelace',
                email: 'ada@example.test',
                email_verified_at: null,
                created_at: '',
                updated_at: '',
                is_admin: false,
            },
            balance: null as string | null,
        },
        creditPacks: [{ key: 'usd_5', label: '$5.00' }],
    },
}));

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');

    return {
        useForm: (
            await vi.importActual<typeof import('@inertiajs/vue3')>(
                '@inertiajs/vue3',
            )
        ).useForm,
        usePage: () => page,
        router: { flushAll: () => undefined },
        // A plain anchor: the header needs no navigation in this test.
        Link: vue.defineComponent({
            props: { href: { type: [String, Object], required: true } },
            setup(props, { slots }) {
                return () =>
                    vue.h(
                        'a',
                        {
                            href:
                                typeof props.href === 'string'
                                    ? props.href
                                    : (props.href as { url: string }).url,
                        },
                        slots.default?.(),
                    );
            },
        }),
    };
});

let app: App | undefined;

async function render(balance: string | null): Promise<HTMLElement> {
    page.props.auth.balance = balance;
    const root = document.createElement('div');
    document.body.append(root);
    app = createApp(defineComponent({ render: () => h(AppHeader) }));
    app.mount(root);
    await nextTick();

    return root;
}

afterEach(() => {
    app?.unmount();
    app = undefined;
    document.body.innerHTML = '';
});

/** True when no ancestor of the element hides it at some width (`hidden`, `lg:hidden`). */
function shownAtEachWidth(element: Element): boolean {
    for (let node = element.parentElement; node; node = node.parentElement) {
        if (
            node.classList.contains('hidden') ||
            node.classList.contains('lg:hidden')
        ) {
            return false;
        }
    }

    return true;
}

describe('AppHeader', () => {
    it('shows the balance, labeled, at desktop and mobile widths', async () => {
        const root = await render('-$0.0461');

        const badges = root.querySelectorAll('[data-slot=balance]');
        expect(badges).toHaveLength(1);
        const badge = badges[0]!;
        expect(
            [...badge.querySelectorAll('span')].map((span) =>
                span.textContent?.trim(),
            ),
        ).toEqual(['Balance', '-$0.0461']);
        // A space between the label and the amount, so copied text and a screen reader do not run them together.
        expect(badge.textContent).toMatch(/Balance\s+-\$0\.0461/);
        // One badge outside the desktop menu and the mobile menu, so each width shows it.
        expect(shownAtEachWidth(badge)).toBe(true);
    });

    it('shows the Buy credits button next to the balance, at each width', async () => {
        const root = await render('$0.00');

        const button = root.querySelector('[data-test=buy-credits-button]')!;
        expect(button.textContent?.trim()).toBe('Buy credits');
        expect(
            button.previousElementSibling?.matches('[data-slot=balance]'),
        ).toBe(true);
        expect(shownAtEachWidth(button)).toBe(true);
    });

    it('shows no balance and no Buy credits button for a null balance', async () => {
        const root = await render(null);

        expect(root.querySelector('[data-slot=balance]')).toBeNull();
        expect(root.querySelector('[data-test=buy-credits-button]')).toBeNull();
    });
});
