<?php

use App\Credits\CreditLedger;
use App\Credits\PurchaseCredits;
use App\Enums\CreditEntryType;
use App\Enums\CreditPack;
use App\Models\CreditEntry;
use App\Models\User;
use Illuminate\Support\Str;

// The action itself, with no HTTP request.

test('a purchase posts one purchase entry of the pack amount with its key', function () {
    $user = User::factory()->create();
    $key = (string) Str::uuid();

    app(PurchaseCredits::class)->handle($user, CreditPack::Usd10, $key);

    $entry = CreditEntry::query()->sole();
    expect($entry->user_id)->toBe($user->id)
        ->and($entry->type)->toBe(CreditEntryType::Purchase)
        ->and($entry->amount->nanos())->toBe(10_000_000_000)
        ->and($entry->idempotency_key)->toBe($key)
        ->and($entry->generation_id)->toBeNull()
        ->and($entry->charge_id)->toBeNull()
        ->and(app(CreditLedger::class)->balance($user)->format())->toBe('$10.00');
});

test('a second call with the same key leaves one row, also for another pack', function () {
    $user = User::factory()->create();
    $key = (string) Str::uuid();

    $first = app(PurchaseCredits::class)->handle($user, CreditPack::Usd5, $key);
    $again = app(PurchaseCredits::class)->handle($user, CreditPack::Usd5, $key);
    $other = app(PurchaseCredits::class)->handle($user, CreditPack::Usd25, $key);

    expect($first?->nanos())->toBe(5_000_000_000)
        ->and($again?->nanos())->toBe(5_000_000_000)
        ->and($other?->nanos())->toBe(5_000_000_000)
        ->and(CreditEntry::query()->count())->toBe(1)
        ->and(app(CreditLedger::class)->balance($user)->nanos())->toBe(5_000_000_000);
});

test('the key of another user returns null and writes nothing', function () {
    $key = (string) Str::uuid();
    app(PurchaseCredits::class)->handle(User::factory()->create(), CreditPack::Usd5, $key);
    $second = User::factory()->create();

    expect(app(PurchaseCredits::class)->handle($second, CreditPack::Usd25, $key))->toBeNull()
        ->and(CreditEntry::query()->where('user_id', $second->id)->count())->toBe(0);
});

test('two keys buy twice', function () {
    $user = User::factory()->create();

    app(PurchaseCredits::class)->handle($user, CreditPack::Usd5, (string) Str::uuid());
    app(PurchaseCredits::class)->handle($user, CreditPack::Usd25, (string) Str::uuid());

    expect(CreditEntry::query()->count())->toBe(2)
        ->and(app(CreditLedger::class)->balance($user)->format())->toBe('$30.00');
});

test('the packs are $5, $10 and $25 in nanodollars', function (CreditPack $pack, int $nanos, string $label) {
    expect($pack->amount()->nanos())->toBe($nanos)
        ->and($pack->amount()->format())->toBe($label);
})->with([
    'usd_5' => [CreditPack::Usd5, 5_000_000_000, '$5.00'],
    'usd_10' => [CreditPack::Usd10, 10_000_000_000, '$10.00'],
    'usd_25' => [CreditPack::Usd25, 25_000_000_000, '$25.00'],
]);
