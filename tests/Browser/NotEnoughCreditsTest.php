<?php

use App\Models\Generation;
use App\Models\User;

/*
 * Generate with too few credits (ASGN-41): the server says the estimate is not affordable, so
 * Generate is off and says why before the click; a pack bought from the note turns it back on.
 */

test('Generate is off with too few credits, and a pack bought from the note turns it on', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('generate'));

    $page->fill('prompt', 'A lighthouse on a cliff at dawn')
        ->assertSeeIn('[data-test=not-enough-credits][role=alert]', 'Not enough credits.')
        ->assertSeeIn('[data-test=available-balance]', '$0.00')
        ->assertDisabled('@generate-button');

    $page->click('@buy-credits-inline-button')
        ->click('@buy-pack-usd_5')
        ->assertSeeIn('[data-test=available-balance]', '$5.00')
        ->assertMissing('[data-test=not-enough-credits]')
        ->assertEnabled('@generate-button');

    $page->press('@generate-button')
        ->assertPathIs('/history')
        ->assertNoJavaScriptErrors();

    expect(Generation::query()->count())->toBe(1);
});
