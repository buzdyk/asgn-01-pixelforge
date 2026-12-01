<?php

use App\Http\Controllers\HistoryController;
use App\Models\Generation;
use App\Models\User;

/*
 * "Try again" from a row low in History: the server redirects to History, where the new pending
 * copy is the top row, so the page lands on the top and the user sees it (ui.md §4).
 */

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock (ADR 0016).
    $this->freezeSecond();
});

test('Try again on a row low in History lands on the top of History, on the new pending row', function () {
    $user = User::factory()->create();

    // The source is the oldest row of page 1, so the page must scroll to reach it. The other rows
    // are terminal and cannot retry, so the page does not poll and has one "Try again" button.
    Generation::factory()->for($user)->failed()->create(['prompt' => 'The source, at the bottom', 'created_at' => now()->subHour()]);
    Generation::factory()->for($user)->rejected()->count(HistoryController::PER_PAGE - 1)->create(['created_at' => now()->subMinutes(30)]);

    $this->actingAs($user);

    $page = visit(route('history'));

    $page->assertSee('The source, at the bottom')
        ->script('window.scrollTo(0, document.body.scrollHeight)');

    $page->assertScript('window.scrollY > 0');

    $page->click('[data-test=retry-button]');

    // On each frame until the top row is the new pending copy of the source, then one frame more
    // for the scroll of the visit: the scroll offset there.
    $page->assertScript(<<<'JS'
        function () {
            const topRow = () => document.querySelector('[role=status]')?.closest('li');
            const isCopy = (row) => row?.querySelector('[role=status]')?.textContent.trim() === 'Waiting'
                && row.textContent.includes('The source, at the bottom');

            return new Promise((resolve) => {
                const check = () => isCopy(topRow())
                    ? requestAnimationFrame(() => resolve(window.scrollY))
                    : requestAnimationFrame(check);
                check();
            });
        }
        JS, 0);

    $page->assertNoJavaScriptErrors();

    expect(Generation::query()->whereNotNull('retry_of_id')->count())->toBe(1);
});
