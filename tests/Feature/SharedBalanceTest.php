<?php

use App\Credits\CreditLedger;
use App\Models\Charge;
use App\Models\User;
use App\Money\Money;
use Inertia\Testing\AssertableInertia as Assert;

test('a signed-in user gets the balance as a display string', function (Closure $setup, string $balance) {
    $user = $setup();

    $this->actingAs($user)
        ->get(route('generate'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.balance', $balance));
})->with([
    'no entries' => [fn () => User::factory()->create(), '$0.00'],
    'a charge below zero' => [function () {
        $charge = Charge::factory()->create(['user_charge' => Money::ofNanos(46_125_000)]);
        app(CreditLedger::class)->postCharge($charge);

        return User::query()->findOrFail($charge->user_id);
    }, '-$0.0461'],
]);

test('a guest gets a null balance', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.balance', null));
});
