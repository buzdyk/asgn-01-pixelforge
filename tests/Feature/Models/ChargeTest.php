<?php

use App\Models\Charge;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('a second charge for one generation fails at insert', function () {
    $first = Charge::factory()->create();

    // The savepoint of DB::transaction() keeps the test transaction usable after the error.
    expect(fn () => DB::transaction(fn () => Charge::factory()->create(['generation_id' => $first->generation_id])))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(Charge::query()->where('generation_id', $first->generation_id)->count())->toBe(1);
});

test('a charge for the generation of another user fails at insert', function () {
    $generation = Generation::factory()->succeeded()->create();
    $other = User::factory()->create();

    // The savepoint of DB::transaction() keeps the test transaction usable after the error.
    expect(fn () => DB::transaction(fn () => Charge::factory()->create([
        'generation_id' => $generation->id,
        'user_id' => $other->id,
    ])))->toThrow(QueryException::class, 'charges_generation_id_user_id_foreign');

    expect(Charge::query()->count())->toBe(0);
});

test('a user who has a charge cannot be deleted', function () {
    $charge = Charge::factory()->create();

    // A charge's user owns its generation, so the delete meets the foreign key of generations
    // too; Postgres reports one of them. The restrict of charges.user_id is checked on the schema.
    expect(fn () => DB::transaction(fn () => User::query()->whereKey($charge->user_id)->delete()))
        ->toThrow(QueryException::class);

    expect(User::query()->whereKey($charge->user_id)->exists())->toBeTrue();
    expect(Charge::query()->whereKey($charge->id)->count())->toBe(1);

    $onDelete = DB::scalar("select confdeltype from pg_constraint where conname = 'charges_user_id_foreign'");
    expect($onDelete)->toBe('r');
});

test('a generation that has a charge cannot be deleted', function () {
    $charge = Charge::factory()->create();

    expect(fn () => DB::transaction(fn () => Generation::query()->whereKey($charge->generation_id)->delete()))
        ->toThrow(QueryException::class, 'charges_generation_id_user_id_foreign');

    expect(Generation::query()->whereKey($charge->generation_id)->exists())->toBeTrue();
    expect(Charge::query()->count())->toBe(1);
});

test('the factory copies its succeeded generation and charges the cost plus 25%', function () {
    $charge = Charge::factory()->create()->fresh();
    $generation = $charge->generation()->firstOrFail();

    expect($charge->user_charge->nanos())->toBe(intdiv($charge->provider_cost->nanos() * 5, 4))
        ->and($charge->user_id)->toBe($generation->user_id)
        ->and($charge->completed_at->equalTo($generation->completed_at))->toBeTrue()
        ->and($charge->provider_cost->equals($generation->provider_cost ?? Money::zero()))->toBeTrue();
});

test('the money columns read as Money', function () {
    $charge = Charge::factory()->create()->fresh();

    expect($charge->provider_cost)->toBeInstanceOf(Money::class)
        ->and($charge->user_charge)->toBeInstanceOf(Money::class);
});

test('a user has many charges and a generation has one charge', function () {
    $charge = Charge::factory()->create();
    $generation = Generation::query()->with('charge')->findOrFail($charge->generation_id);

    expect($generation->charge?->id)->toBe($charge->id)
        ->and(User::query()->findOrFail($charge->user_id)->charges()->pluck('id')->all())->toBe([$charge->id]);
});

test('a money column is refused on mass assignment', function (string $attribute) {
    expect(fn () => new Charge([$attribute => Money::zero()]))->toThrow(MassAssignmentException::class);
})->with(['provider_cost', 'user_charge']);
