<?php

use App\Credits\CreditLedger;
use App\Enums\CreditEntryType;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

function ledger(): CreditLedger
{
    return app(CreditLedger::class);
}

test('a user with no entries has a balance of zero', function () {
    $user = User::factory()->create();

    expect(ledger()->balance($user)->isZero())->toBeTrue()
        ->and(ledger()->balance($user)->format())->toBe('$0.00');
});

test('charges from before the ledger do not count: the balance is zero', function () {
    $charge = Charge::factory()->create();

    expect(ledger()->balance(User::query()->findOrFail($charge->user_id))->format())->toBe('$0.00');
});

test('the balance is the sum of the entries of the user, and only of the user', function () {
    $charge = Charge::factory()->create();
    $user = User::query()->findOrFail($charge->user_id);
    $other = Charge::factory()->create();
    $now = now();

    DB::table('credit_entries')->insert([
        ['user_id' => $user->id, 'type' => 'purchase', 'amount' => 5_000_000_000, 'idempotency_key' => 'buy-1', 'generation_id' => null, 'charge_id' => null, 'created_at' => $now],
        ['user_id' => $user->id, 'type' => 'hold', 'amount' => -500_000_000, 'idempotency_key' => null, 'generation_id' => $charge->generation_id, 'charge_id' => null, 'created_at' => $now],
        ['user_id' => $user->id, 'type' => 'release', 'amount' => 500_000_000, 'idempotency_key' => null, 'generation_id' => $charge->generation_id, 'charge_id' => null, 'created_at' => $now],
        ['user_id' => $user->id, 'type' => 'charge', 'amount' => -381_887_500, 'idempotency_key' => null, 'generation_id' => $charge->generation_id, 'charge_id' => $charge->id, 'created_at' => $now],
        ['user_id' => $other->user_id, 'type' => 'purchase', 'amount' => 7_000_000_000, 'idempotency_key' => 'buy-2', 'generation_id' => null, 'charge_id' => null, 'created_at' => $now],
    ]);

    expect(ledger()->balance($user)->nanos())->toBe(4_618_112_500)
        ->and(ledger()->balance(User::query()->findOrFail($other->user_id))->nanos())->toBe(7_000_000_000);
});

test('postCharge posts the user charge of the row, below zero, with its generation and its charge', function () {
    $charge = Charge::factory()->create();

    $entry = ledger()->postCharge($charge);

    $row = CreditEntry::query()->sole();
    expect($row->id)->toBe($entry->id)
        ->and($row->type)->toBe(CreditEntryType::Charge)
        ->and($row->amount->nanos())->toBe(-$charge->user_charge->nanos())
        ->and($row->user_id)->toBe($charge->user_id)
        ->and($row->generation_id)->toBe($charge->generation_id)
        ->and($row->charge_id)->toBe($charge->id)
        ->and($row->idempotency_key)->toBeNull()
        ->and($row->created_at)->not->toBeNull()
        ->and(ledger()->balance(User::query()->findOrFail($charge->user_id))->nanos())->toBe(-$charge->user_charge->nanos());
});

test('postCharge of one charge twice fails at insert and keeps one entry', function () {
    $charge = Charge::factory()->create();
    ledger()->postCharge($charge);

    expect(fn () => DB::transaction(fn () => ledger()->postCharge($charge)))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(CreditEntry::query()->count())->toBe(1);
});

test('a user has many credit entries', function () {
    $charge = Charge::factory()->create();
    $entry = ledger()->postCharge($charge);
    Generation::factory()->create();

    expect(User::query()->findOrFail($charge->user_id)->creditEntries()->pluck('id')->all())->toBe([$entry->id]);
});
