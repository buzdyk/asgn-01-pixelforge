<?php

use App\Credits\CreditLedger;
use App\Models\Charge;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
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

test('a partial reload that leaves out auth does not sum the balance', function () {
    $user = User::factory()->create();
    $version = $this->actingAs($user)->get(route('history'))->viewData('page')['version'];

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get(route('history'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'History',
        'X-Inertia-Partial-Data' => 'generations',
    ])->assertOk()->assertJsonMissingPath('props.auth');

    expect(collect($queries)->filter(fn (string $sql) => str_contains($sql, 'credit_entries'))->all())->toBe([]);
});

test('a status poll gets the balance with its props', function () {
    $charge = Charge::factory()->create(['user_charge' => Money::ofNanos(46_125_000)]);
    app(CreditLedger::class)->postCharge($charge);
    $user = User::query()->findOrFail($charge->user_id);
    $version = $this->actingAs($user)->get(route('history'))->viewData('page')['version'];

    // The only list of useStatusPoll on the History page.
    $response = $this->actingAs($user)->get(route('history'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'History',
        'X-Inertia-Partial-Data' => 'generations,auth.balance',
    ]);

    $response->assertOk();
    expect($response->json('props.auth'))->toBe(['balance' => '-$0.0461'])
        ->and($response->json('props.generations'))->not->toBeNull();
});
