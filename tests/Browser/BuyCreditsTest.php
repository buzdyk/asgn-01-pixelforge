<?php

use App\Models\CreditEntry;
use App\Models\User;
use Tests\Browser\HeldRequests;

/*
 * Buy credits from the header (ASGN-39): the pack buttons are disabled while the purchase is in
 * flight, and the badge shows the new balance after the redirect, with no full page load.
 */

test('a pack bought from the header dialog shows in the badge with no reload', function (int $width, int $height) {
    $this->actingAs(User::factory()->create());

    $page = visit(route('generate'));

    $page->resize($width, $height)
        ->assertSeeIn('[data-slot=balance]', '$0.00')
        ->script('window.__noReload = true');

    $page->click('@buy-credits-button')
        ->assertSeeIn('[data-slot=dialog-description]', 'A test purchase: no real payment.');

    $purchase = HeldRequests::withHeader($page, 'X-Inertia', 'true');

    $page->click('@buy-pack-usd_10');
    $purchase->assertHeld(1);

    $page->assertDisabled('@buy-pack-usd_5')
        ->assertDisabled('@buy-pack-usd_10')
        ->assertDisabled('@buy-pack-usd_25');

    $purchase->release();

    $page->assertSeeIn('[data-slot=balance]', '$10.00')
        ->assertSee('Added $10.00 to your balance.')
        ->assertScript('window.__noReload', true)
        ->assertNoJavaScriptErrors();

    expect(CreditEntry::query()->count())->toBe(1);
})->with([
    '390 px' => [390, 844],
    '1280 px' => [1280, 720],
]);
