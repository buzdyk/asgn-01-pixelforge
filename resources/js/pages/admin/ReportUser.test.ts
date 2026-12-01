import type { App } from 'vue';
import { createApp, h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import ReportUser from './ReportUser.vue';

/** The errors that the server shares on the page, as after a redirect. */
const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: () => null,
    usePage: () => ({ props: { errors: page.errors } }),
}));

const ZERO = '$0.000000000';

let app: App | undefined;

async function mount(): Promise<HTMLElement> {
    const root = document.createElement('div');
    app = createApp({
        render: () =>
            h(ReportUser, {
                range: { from: '2026-11-02', to: '2026-12-01' },
                user: {
                    id: 7,
                    name: 'Ada',
                    email: 'ada@example.test',
                    anonymized: false,
                },
                totals: {
                    generations: 0,
                    charged: ZERO,
                    providerCost: ZERO,
                    profit: ZERO,
                },
                charges: {
                    data: [],
                    links: { first: null, last: null, prev: null, next: null },
                    meta: {
                        current_page: 1,
                        last_page: 1,
                        per_page: 20,
                        total: 0,
                        from: null,
                        to: null,
                    },
                },
            }),
    });
    app.mount(root);
    await nextTick();

    return root;
}

afterEach(() => {
    app?.unmount();
    app = undefined;
    page.errors = {};
});

describe('admin/ReportUser', () => {
    it('shows the range errors of the page in an alert with a link to the report', async () => {
        page.errors = {
            from: 'The start date must be on or before the end date (2026-11-09).',
        };

        const root = await mount();
        const alert = root.querySelector('[role="alert"]');

        expect(alert?.textContent).toContain(
            'The start date must be on or before the end date (2026-11-09).',
        );
        expect(
            [...(alert?.querySelectorAll('a') ?? [])].map((a) =>
                a.getAttribute('href'),
            ),
        ).toContain('/admin/report');
    });

    it('names the date of each error when both dates carry the same message', async () => {
        page.errors = {
            from: 'Enter a date as YYYY-MM-DD.',
            to: 'Enter a date as YYYY-MM-DD.',
        };

        const root = await mount();
        const lines = [...root.querySelectorAll('[role="alert"] p')].map((p) =>
            p.textContent?.trim(),
        );

        expect(lines).toContain('Start date: Enter a date as YYYY-MM-DD.');
        expect(lines).toContain('End date: Enter a date as YYYY-MM-DD.');
    });

    it('shows a single error of the whole range as the server wrote it', async () => {
        page.errors = {
            from: 'A range can have at most 366 days. This one has 367.',
        };

        const root = await mount();
        const lines = [...root.querySelectorAll('[role="alert"] p')].map((p) =>
            p.textContent?.trim(),
        );

        expect(lines).toContain(
            'A range can have at most 366 days. This one has 367.',
        );
        expect(lines.join(' ')).not.toContain('Start date:');
    });

    it('shows no alert when the page has no error', async () => {
        const root = await mount();

        expect(root.querySelector('[role="alert"]')).toBeNull();
    });
});
