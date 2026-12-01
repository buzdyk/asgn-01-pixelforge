<?php

use App\Enums\CreditEntryType;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Inserts one raw row of credit_entries, so a row the model would not build still reaches the
 * database and its constraints.
 *
 * @param  array<string, mixed>  $row
 */
function insertCreditEntry(array $row): void
{
    DB::table('credit_entries')->insert($row + ['created_at' => now()]);
}

/**
 * The rows of a user: a generation with its charge, and the generation of another user.
 *
 * @return array{user_id: int, generation_id: string, charge_id: int, other_generation_id: string}
 */
function creditEntryContext(): array
{
    $charge = Charge::factory()->create();

    return [
        'user_id' => $charge->user_id,
        'generation_id' => $charge->generation_id,
        'charge_id' => $charge->id,
        'other_generation_id' => Generation::factory()->create()->id,
    ];
}

test('the database checks each entry', function (Closure $build, ?string $exception, ?string $constraint) {
    $context = creditEntryContext();
    // A builder may insert a first entry, which the row then repeats.
    $row = $build($context);
    $count = CreditEntry::query()->count();

    $insert = fn () => DB::transaction(fn () => insertCreditEntry($row));

    if ($exception === null) {
        $insert();

        expect(CreditEntry::query()->count())->toBe($count + 1);

        return;
    }

    // The savepoint of DB::transaction() keeps the test transaction usable after the error.
    expect($insert)->toThrow($exception, $constraint);

    expect(CreditEntry::query()->count())->toBe($count);
})->with([
    'a purchase with a key, amount > 0, no generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 5_000_000_000, 'idempotency_key' => 'buy-1'],
        null, null,
    ],
    'a hold with a generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1, 'generation_id' => $c['generation_id']],
        null, null,
    ],
    'a release with a generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 1, 'generation_id' => $c['generation_id']],
        null, null,
    ],
    'a charge with a generation and a charge_id' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']],
        null, null,
    ],
    'a charge of zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => 0, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']],
        null, null,
    ],
    'a purchase with a key that is already used' => [
        function (array $c) {
            insertCreditEntry(['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 1, 'idempotency_key' => 'buy-1']);

            return ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 1, 'idempotency_key' => 'buy-1'];
        },
        UniqueConstraintViolationException::class, 'credit_entries_idempotency_key_unique',
    ],
    'a purchase with no key' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 1],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a purchase with a generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 1, 'idempotency_key' => 'buy-1', 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a hold with no generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a release with no generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 1],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a charge with no generation' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'charge_id' => $c['charge_id']],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a hold with a key' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1, 'generation_id' => $c['generation_id'], 'idempotency_key' => 'hold-1'],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a release with a key' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 1, 'generation_id' => $c['generation_id'], 'idempotency_key' => 'release-1'],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a charge with a key' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id'], 'idempotency_key' => 'charge-1'],
        QueryException::class, 'credit_entries_link_check',
    ],
    'a second hold of one generation' => [
        function (array $c) {
            insertCreditEntry(['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1, 'generation_id' => $c['generation_id']]);

            return ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -2, 'generation_id' => $c['generation_id']];
        },
        UniqueConstraintViolationException::class, 'credit_entries_generation_id_type_unique',
    ],
    'a second release of one generation' => [
        function (array $c) {
            insertCreditEntry(['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 1, 'generation_id' => $c['generation_id']]);

            return ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 2, 'generation_id' => $c['generation_id']];
        },
        UniqueConstraintViolationException::class, 'credit_entries_generation_id_type_unique',
    ],
    'a second charge of one generation, with another charge_id' => [
        function (array $c) {
            insertCreditEntry(['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']]);
            $other = Charge::factory()->create();

            return ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'generation_id' => $c['generation_id'], 'charge_id' => $other->id];
        },
        UniqueConstraintViolationException::class, 'credit_entries_generation_id_type_unique',
    ],
    'a charge with no charge_id' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => -1, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_charge_id_check',
    ],
    'a hold with a charge_id' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']],
        QueryException::class, 'credit_entries_charge_id_check',
    ],
    'a release with a charge_id' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']],
        QueryException::class, 'credit_entries_charge_id_check',
    ],
    'a purchase with a charge_id' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 1, 'idempotency_key' => 'buy-1', 'charge_id' => $c['charge_id']],
        QueryException::class, 'credit_entries_charge_id_check',
    ],
    'a purchase of zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => 0, 'idempotency_key' => 'buy-1'],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a purchase below zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'purchase', 'amount' => -1, 'idempotency_key' => 'buy-1'],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a release of zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => 0, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a release below zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'release', 'amount' => -1, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a hold of zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => 0, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a hold above zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => 1, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'a charge above zero' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'charge', 'amount' => 1, 'generation_id' => $c['generation_id'], 'charge_id' => $c['charge_id']],
        QueryException::class, 'credit_entries_sign_check',
    ],
    'the generation of another user' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'hold', 'amount' => -1, 'generation_id' => $c['other_generation_id']],
        QueryException::class, 'credit_entries_generation_id_user_id_foreign',
    ],
    'a type that is not in the enum' => [
        fn (array $c) => ['user_id' => $c['user_id'], 'type' => 'refund', 'amount' => 1, 'generation_id' => $c['generation_id']],
        QueryException::class, 'credit_entries_type_check',
    ],
]);

test('the type check lists the cases of the enum', function () {
    $definition = DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'credit_entries_type_check'");

    preg_match_all("/'([a-z]+)'/", (string) $definition, $matches);
    $values = $matches[1];
    sort($values);
    $cases = array_map(fn (CreditEntryType $type) => $type->value, CreditEntryType::cases());
    sort($cases);

    expect($values)->toBe($cases);
});

test('an update or a delete of an entry raises, and the row stays', function (string $statement) {
    $context = creditEntryContext();
    insertCreditEntry(['user_id' => $context['user_id'], 'type' => 'hold', 'amount' => -5, 'generation_id' => $context['generation_id']]);
    $before = DB::table('credit_entries')->sole();

    expect(fn () => DB::transaction(fn () => DB::statement($statement)))
        ->toThrow(QueryException::class, 'credit_entries is append-only');

    expect(DB::table('credit_entries')->sole())->toEqual($before);
})->with([
    'update' => ['update credit_entries set amount = -1'],
    'delete' => ['delete from credit_entries'],
]);

test('the model cannot update an entry either', function () {
    $context = creditEntryContext();
    insertCreditEntry(['user_id' => $context['user_id'], 'type' => 'hold', 'amount' => -5, 'generation_id' => $context['generation_id']]);
    $entry = CreditEntry::query()->sole();

    $entry->amount = Money::ofNanos(-1);

    expect(fn () => DB::transaction(fn () => $entry->save()))->toThrow(QueryException::class, 'credit_entries is append-only');
    expect(fn () => DB::transaction(fn () => $entry->delete()))->toThrow(QueryException::class, 'credit_entries is append-only');

    expect(CreditEntry::query()->sole()->amount->nanos())->toBe(-5);
});

test('an entry reads its type as the enum and its amount as Money', function () {
    $context = creditEntryContext();
    insertCreditEntry(['user_id' => $context['user_id'], 'type' => 'hold', 'amount' => -5, 'generation_id' => $context['generation_id']]);

    $entry = CreditEntry::query()->sole();

    expect($entry->type)->toBe(CreditEntryType::Hold)
        ->and($entry->amount)->toBeInstanceOf(Money::class)
        ->and($entry->user->id)->toBe($context['user_id']);
});

test('an index leads with user_id, for the balance of a user', function () {
    // A foreign key adds no index on Postgres; CreditLedger::balance() filters by user_id.
    $definitions = DB::table('pg_indexes')
        ->where('schemaname', DB::raw('current_schema()'))
        ->where('tablename', 'credit_entries')
        ->pluck('indexdef');

    expect($definitions->contains(fn (string $definition) => preg_match('/ USING \w+ \(user_id[,)]/', $definition) === 1))
        ->toBeTrue("No index of credit_entries leads with user_id:\n".$definitions->implode("\n"));
});
