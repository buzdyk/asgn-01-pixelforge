import type { App } from 'vue';
import { createApp, h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import ReportFilter from './ReportFilter.vue';

/** The errors that the server shares on the page, as after a redirect. */
const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { errors: page.errors } }),
}));

let app: App | undefined;

async function mount(): Promise<HTMLElement> {
    const root = document.createElement('div');
    app = createApp({
        render: () =>
            h(ReportFilter, {
                range: { from: '2026-11-02', to: '2026-12-01' },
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

describe('ReportFilter', () => {
    it('shows the errors of the page at load, next to their fields', async () => {
        page.errors = {
            from: 'The start date must be on or before the end date (2026-11-09).',
            to: 'Enter a date as YYYY-MM-DD.',
        };

        const root = await mount();

        expect(root.textContent).toContain(
            'The start date must be on or before the end date (2026-11-09).',
        );
        expect(root.textContent).toContain('Enter a date as YYYY-MM-DD.');
        expect(
            root.querySelector('#report-from')?.getAttribute('aria-invalid'),
        ).toBe('true');
        expect(
            root.querySelector('#report-to')?.getAttribute('aria-invalid'),
        ).toBe('true');
    });

    it('says at load that the fields show the default range, not the link', async () => {
        page.errors = { to: 'Enter a date as YYYY-MM-DD.' };

        const root = await mount();

        expect(root.textContent).toContain(
            'The range of the link cannot be shown. Below is the default range instead.',
        );
    });

    it('shows no error when the page has none', async () => {
        const root = await mount();

        expect(root.textContent).not.toContain(
            'The range of the link cannot be shown',
        );

        expect(
            root.querySelector('#report-from')?.hasAttribute('aria-invalid'),
        ).toBe(false);
        expect(
            root.querySelector('#report-to')?.hasAttribute('aria-invalid'),
        ).toBe(false);
    });
});
