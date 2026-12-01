<?php

use App\Http\Controllers\HistoryController;
use App\Models\Generation;
use App\Models\User;
use Tests\Browser\HeldRequests;

/*
 * The poll race of ASGN-26: a poll of page 1 (ADR 0010) that is in flight when the user clicks
 * Next must not land its rows on page 2. Inertia cancels the poll when the page is left; this
 * test fails if a change of Inertia drops that cancel.
 */

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock (ADR 0017).
    $this->freezeSecond();
});

test('a poll of page 1 in flight when the user clicks Next does not land on page 2', function () {
    $user = User::factory()->create();

    // Page 2, the oldest: terminal rows, so page 2 does not poll.
    Generation::factory()->for($user)->failed()->create(['prompt' => 'Page two, older', 'created_at' => now()->subHours(3)]);
    Generation::factory()->for($user)->failed()->create(['prompt' => 'Page two, newer', 'created_at' => now()->subHours(2)]);

    // Page 1: terminal rows and the newest one in flight, so page 1 polls.
    Generation::factory()->for($user)->failed()->count(HistoryController::PER_PAGE - 1)->create(['prompt' => 'Page one', 'created_at' => now()->subHour()]);
    Generation::factory()->for($user)->processing()->create(['prompt' => 'Page one, in flight']);

    $this->actingAs($user);

    $page = visit(route('history'));

    $page->assertSee('Page one, in flight')
        ->assertSee('Page 1 of 2');

    $poll = HeldRequests::withHeader($page, 'X-Inertia-Partial-Data', 'generations,auth.balance')
        ->assertHeld(1);

    $page->click('Next')
        ->assertSee('Page 2 of 2');

    $poll->release();

    $page->assertSee('Page 2 of 2')
        ->assertSee('Page two, newer')
        ->assertSee('Page two, older')
        ->assertDontSee('Page one')
        ->assertNoJavaScriptErrors();
});
