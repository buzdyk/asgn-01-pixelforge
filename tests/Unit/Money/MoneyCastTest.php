<?php

use App\Casts\MoneyCast;
use App\Money\Money;
use Illuminate\Database\Eloquent\Model;

// A pure unit test: the cast never touches the database.

function moneyCastModel(): Model
{
    return new class extends Model {};
}

it('gets Money from a bigint and null from null', function (mixed $stored, ?int $nanos) {
    $money = (new MoneyCast)->get(moneyCastModel(), 'amount', $stored, []);

    expect($money?->nanos())->toBe($nanos);
})->with([
    'bigint' => [46_125_000, 46_125_000],
    'negative bigint' => [-500_000_000, -500_000_000],
    'bigint as a string' => ['46125000', 46_125_000],
    'null' => [null, null],
]);

it('sets the nanos of Money and null for null', function (?Money $money, ?int $stored) {
    expect((new MoneyCast)->set(moneyCastModel(), 'amount', $money, []))->toBe($stored);
})->with([
    'Money' => [fn () => Money::parse('0.046125000'), 46_125_000],
    'null' => [null, null],
]);

it('refuses to set anything but Money or null', function (mixed $value) {
    expect(fn () => (new MoneyCast)->set(moneyCastModel(), 'amount', $value, []))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'int' => [46_125_000],
    'float' => [0.046125],
    'string' => ['0.046125000'],
]);

it('refuses to get a value that is not a bigint', function (mixed $stored) {
    expect(fn () => (new MoneyCast)->get(moneyCastModel(), 'amount', $stored, []))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'float' => [0.5],
    'decimal string' => ['0.5'],
    'string past the int range' => ['9223372036854775808'],
]);
