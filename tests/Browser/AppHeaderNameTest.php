<?php

use App\Credits\CreditLedger;
use App\Models\Charge;
use App\Models\User;
use App\Money\Money;

/** A user below zero, so the badge is as wide as it gets after a charge. */
function chargedUser(): User
{
    $charge = Charge::factory()->create(['user_charge' => Money::ofNanos(80_518_750)]);
    app(CreditLedger::class)->postCharge($charge);

    return User::query()->findOrFail($charge->user_id);
}

/** How the header draws the app name of its logo link: 'full', or 'cut' by its truncate span. */
function appNameScript(): string
{
    return <<<'JS'
(() => {
    const span = document.querySelector('a[href$="/generate"] span.truncate');
    return span.scrollWidth <= span.clientWidth ? 'full' : 'cut';
})()
JS;
}

test('at 390 px the header shows the app name in full, and the badge keeps its label for screen readers', function () {
    $this->actingAs(chargedUser());

    visit(route('generate'))
        ->resize(390, 844)
        ->assertSeeIn('[data-slot=balance]', '-$0.0805')
        ->assertScript(appNameScript(), 'full')
        ->assertScript("document.querySelector('[data-slot=balance]').textContent.trim().split(/\\s+/)", ['Balance', '-$0.0805'])
        ->assertNoJavaScriptErrors();
});

test('at 1280 px the header shows the app name in full next to the balance', function () {
    $this->actingAs(chargedUser());

    visit(route('generate'))
        ->resize(1280, 720)
        ->assertSeeIn('[data-slot=balance]', '-$0.0805')
        ->assertScript(appNameScript(), 'full')
        ->assertNoJavaScriptErrors();
});
