import type { App } from 'vue';
import { createApp, h, nextTick } from 'vue';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import DayTable from './DayTable.vue';
import type { ReportDay, UsageComparison, UsageDay } from './types';

const ZERO = '$0.000000000';

const amounts = { charged: ZERO, providerCost: ZERO, profit: ZERO };

const days: ReportDay[] = [
    { date: '2026-11-01', generations: 2, ...amounts },
    { date: '2026-11-02', generations: 0, ...amounts },
];

function usage(date: string, ours: number, theirs: number): UsageDay {
    return {
        date,
        matches: ours === theirs,
        ours: { generations: ours, cost: '$0.169080000' },
        theirs: { generations: theirs, cost: '$0.169080000' },
        diff: { generations: ours - theirs, cost: ZERO },
    };
}

let app: App | undefined;

async function mount(
    comparison: UsageComparison | undefined,
    reloading = false,
): Promise<HTMLElement> {
    const root = document.createElement('div');
    app = createApp({
        render: () =>
            h(DayTable, {
                days,
                totals: { generations: 2, ...amounts },
                comparison,
                reloading,
            }),
    });
    app.mount(root);
    await nextTick();

    return root;
}

/** The text of each row, its cells joined by a space. */
function texts(selector: string, root: HTMLElement): string[] {
    return [...root.querySelectorAll(selector)].map((row) =>
        [...row.children]
            .map((cell) => cell.textContent?.replace(/\s+/g, ' ').trim())
            .join(' '),
    );
}

/** The body rows of the day table. */
function rows(root: HTMLElement): string[] {
    return texts(':scope > div > table > tbody > tr', root);
}

afterEach(() => {
    app?.unmount();
    app = undefined;
});

describe('DayTable', () => {
    it('says Matches for a day that matches, with Pixelforge figures', async () => {
        const root = await mount({
            days: [usage('2026-11-01', 2, 2), usage('2026-11-02', 0, 0)],
        });

        expect(rows(root)).toHaveLength(2);
        expect(rows(root)[0]).toContain('Matches');
        expect(rows(root)[0]).toContain('2 · $0.169080000');
        expect(root.querySelector('tfoot')?.textContent).toContain(
            '2 of 2 days match',
        );
    });

    it('highlights a day that differs and shows ours, theirs and the signed difference', async () => {
        const root = await mount({
            days: [usage('2026-11-01', 2, 3), usage('2026-11-02', 0, 0)],
        });

        const body = rows(root);
        expect(body).toHaveLength(3);
        expect(body[0]).toContain('Differs');
        expect(texts('tbody tbody tr', root)).toEqual([
            'Ours 2 $0.169080000',
            'Pixelforge 3 $0.169080000',
            `Difference -1 ${ZERO}`,
        ]);
        expect(body[2]).toContain('Matches');
        expect(
            root.querySelector('tbody > tr')?.getAttribute('class'),
        ).toContain('bg-amber');
    });

    it('counts only the days of the table as matching, not other days of the comparison', async () => {
        const root = await mount({
            days: [
                usage('2026-10-01', 1, 1),
                usage('2026-10-02', 1, 1),
                usage('2026-11-01', 2, 2),
            ],
        });

        expect(root.querySelector('tfoot')?.textContent).toContain(
            '1 of 2 days match',
        );
    });

    it('shows a loading cell until the comparison arrives, and while it reloads', async () => {
        expect(rows(await mount(undefined))[0]).toContain('Loading…');
        app?.unmount();

        const reloading = await mount({ error: 'x' }, true);
        expect(rows(reloading)[0]).toContain('Loading…');
    });

    it('says Not loaded in each cell when the comparison failed', async () => {
        const root = await mount({
            error: "Pixelforge's usage could not load.",
        });

        expect(rows(root).every((row) => row.includes('Not loaded'))).toBe(
            true,
        );
        expect(root.querySelector('tfoot')?.textContent).not.toContain('match');
    });
});
