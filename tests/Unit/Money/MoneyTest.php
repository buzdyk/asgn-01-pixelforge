<?php

use App\Money\Money;

// No declare(strict_types=1) here on purpose: the type checks must hold without it.

dataset('parsed amounts', [
    '9 places' => ['0.046125000', 46_125_000],
    '2 places' => ['12.50', 12_500_000_000],
    'no places' => ['5', 5_000_000_000],
    'negative' => ['-0.5', -500_000_000],
    'zero' => ['0', 0],
    'one nano' => ['0.000000001', 1],
    'largest' => ['9223372036.854775807', PHP_INT_MAX],
    'smallest' => ['-9223372036.854775808', PHP_INT_MIN],
]);

it('parses a decimal string into nanos', function (string $decimal, int $nanos) {
    expect(Money::parse($decimal)->nanos())->toBe($nanos);
})->with('parsed amounts');

dataset('refused inputs', [
    '10 places' => [fn () => Money::parse('0.0461250001'), InvalidArgumentException::class],
    'parse of a float' => [fn () => Money::parse(0.1), InvalidArgumentException::class],
    'parse of an int' => [fn () => Money::parse(5), InvalidArgumentException::class],
    'ofNanos of a float' => [fn () => Money::ofNanos(1.0), InvalidArgumentException::class],
    'ofNanos of a string' => [fn () => Money::ofNanos('5'), InvalidArgumentException::class],
    'empty' => [fn () => Money::parse(''), InvalidArgumentException::class],
    'no integer part' => [fn () => Money::parse('.5'), InvalidArgumentException::class],
    'no decimal places' => [fn () => Money::parse('5.'), InvalidArgumentException::class],
    'plus sign' => [fn () => Money::parse('+1'), InvalidArgumentException::class],
    'exponent' => [fn () => Money::parse('1e-3'), InvalidArgumentException::class],
    'leading space' => [fn () => Money::parse(' 1.0'), InvalidArgumentException::class],
    'trailing newline' => [fn () => Money::parse("1.0\n"), InvalidArgumentException::class],
    'thousands separator' => [fn () => Money::parse('1,000.00'), InvalidArgumentException::class],
    'not a number' => [fn () => Money::parse('abc'), InvalidArgumentException::class],
    'parse past PHP_INT_MAX' => [fn () => Money::parse('9223372036.854775808'), OverflowException::class],
    'parse past PHP_INT_MIN' => [fn () => Money::parse('-9223372036.854775809'), OverflowException::class],
    'parse of a huge amount' => [fn () => Money::parse('100000000000000000000'), OverflowException::class],
    'add past the range' => [fn () => Money::ofNanos(PHP_INT_MAX)->add(Money::ofNanos(1)), OverflowException::class],
    'add below the range' => [fn () => Money::ofNanos(PHP_INT_MIN)->add(Money::ofNanos(-1)), OverflowException::class],
    'subtract below the range' => [fn () => Money::ofNanos(PHP_INT_MIN)->subtract(Money::ofNanos(1)), OverflowException::class],
    'subtract past the range' => [fn () => Money::ofNanos(PHP_INT_MAX)->subtract(Money::ofNanos(-1)), OverflowException::class],
]);

it('refuses an input that is not an exact amount', function (Closure $call, string $exception) {
    expect($call)->toThrow($exception);
})->with('refused inputs');

dataset('decimals', [
    'fraction' => [46_125_000, '0.046125000'],
    'negative' => [-500_000_000, '-0.500000000'],
    'zero' => [0, '0.000000000'],
    'one nano' => [1, '0.000000001'],
    'minus one nano' => [-1, '-0.000000001'],
    'dollars' => [1_234_500_000_000, '1234.500000000'],
    'largest' => [PHP_INT_MAX, '9223372036.854775807'],
    'smallest' => [PHP_INT_MIN, '-9223372036.854775808'],
]);

it('writes the exact decimal with 9 places', function (int $nanos, string $decimal) {
    $money = Money::ofNanos($nanos);

    expect($money->toDecimal())->toBe($decimal)
        ->and($money->jsonSerialize())->toBe($decimal)
        ->and(json_encode(['amount' => $money]))->toBe('{"amount":"'.$decimal.'"}');
})->with('decimals');

it('parses its own decimal back to the same amount', function (int $nanos) {
    $money = Money::ofNanos($nanos);

    expect(Money::parse($money->toDecimal())->equals($money))->toBeTrue();
})->with([
    46_125_000, -500_000_000, 0, 1, -1, 50_000, 60_000_000, 5_000_000_000,
    1_234_500_000_000, 12_500_000_000, PHP_INT_MAX, PHP_INT_MIN,
]);

dataset('display', [
    'rounds to 4 places' => [46_125_000, '$0.0461'],
    'trims to 2 places' => [60_000_000, '$0.06'],
    'whole dollars' => [5_000_000_000, '$5.00'],
    'zero' => [0, '$0.00'],
    'half-up' => [50_000, '$0.0001'],
    'just under half' => [49_999, '< $0.0001'],
    'one nano' => [1, '< $0.0001'],
    'negative' => [-46_125_000, '-$0.0461'],
    'negative half-up' => [-50_000, '-$0.0001'],
    'tiny negative' => [-1, '> -$0.0001'],
    'thousands' => [1_234_500_000_000, '$1,234.50'],
    'rounds up a whole cent' => [99_995_000, '$0.10'],
    'rounds up to a dollar' => [999_950_000, '$1.00'],
]);

it('formats for display', function (int $nanos, string $display) {
    expect(Money::ofNanos($nanos)->format())->toBe($display);
})->with('display');

it('formats the full amount', function (int $nanos, string $full) {
    expect(Money::ofNanos($nanos)->formatFull())->toBe($full);
})->with([
    [46_125_000, '$0.046125000'],
    [-500_000_000, '-$0.500000000'],
    [1_234_500_000_000, '$1234.500000000'],
]);

it('adds and subtracts exactly', function () {
    $a = Money::parse('0.046125000');
    $b = Money::parse('0.000000001');

    expect($a->add($b)->nanos())->toBe(46_125_001)
        ->and($a->subtract($b)->nanos())->toBe(46_124_999)
        ->and($b->subtract($a)->nanos())->toBe(-46_124_999)
        ->and($a->nanos())->toBe(46_125_000);
});

it('compares amounts', function (int $left, int $right, int $result) {
    $a = Money::ofNanos($left);
    $b = Money::ofNanos($right);

    expect($a->compare($b))->toBe($result)
        ->and($a->equals($b))->toBe($result === 0);
})->with([
    [1, 2, -1],
    [2, 2, 0],
    [3, 2, 1],
    [-1, 0, -1],
]);

it('knows zero and negative amounts', function () {
    expect(Money::zero()->isZero())->toBeTrue()
        ->and(Money::zero()->isNegative())->toBeFalse()
        ->and(Money::ofNanos(-1)->isNegative())->toBeTrue()
        ->and(Money::ofNanos(-1)->isZero())->toBeFalse()
        ->and(Money::ofNanos(1)->isNegative())->toBeFalse()
        ->and(Money::parse('-0')->isZero())->toBeTrue();
});

it('parses with string operations only', function () {
    $source = (string) file_get_contents(__DIR__.'/../../../app/Money/Money.php');

    expect($source)->not->toMatch('/\(float\)|floatval|\bround\(|number_format/');
});

it('adds and subtracts up to the edge of the range', function (Closure $call, int $nanos) {
    expect($call()->nanos())->toBe($nanos);
})->with([
    'add to the largest' => [fn () => Money::ofNanos(PHP_INT_MAX - 1)->add(Money::ofNanos(1)), PHP_INT_MAX],
    'add to the smallest' => [fn () => Money::ofNanos(PHP_INT_MIN + 1)->add(Money::ofNanos(-1)), PHP_INT_MIN],
    'subtract to the smallest' => [fn () => Money::ofNanos(-1)->subtract(Money::ofNanos(PHP_INT_MAX)), PHP_INT_MIN],
    'subtract to the largest' => [fn () => Money::ofNanos(PHP_INT_MAX - 1)->subtract(Money::ofNanos(-1)), PHP_INT_MAX],
    'opposite signs' => [fn () => Money::ofNanos(PHP_INT_MIN)->add(Money::ofNanos(PHP_INT_MAX)), -1],
]);
