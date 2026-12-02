<?php

use App\Enums\Pricing\TokenType;
use App\Exceptions\Pricing\InvalidRateException;
use App\Pricing\Cost;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\Usage;

// The rates are the docs rates unless a row says otherwise.

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function docsRates(array $overrides = []): array
{
    return array_merge([
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function usageOf(mixed $text, mixed $image, mixed $output, mixed $reasoning): array
{
    return [
        'input_text_tokens' => $text,
        'input_image_tokens' => $image,
        'output_tokens' => $output,
        'reasoning_tokens' => $reasoning,
    ];
}

/**
 * @param  array<string, mixed>  $usage
 * @param  array<string, mixed>  $rates  overrides of the docs rates
 */
function costOf(array $usage, array $rates = []): Cost
{
    return (new CostCalculator)->calculate(Usage::fromArray($usage), Rates::fromArray(docsRates($rates)));
}

it('computes the provider cost and the user charge', function (array $usage, string $provider, string $user) {
    $cost = costOf($usage);

    expect($cost->providerCost->toDecimal())->toBe($provider)
        ->and($cost->userCharge->toDecimal())->toBe($user);
})->with([
    'docs example 1' => [usageOf(41, 0, 3_300, 2_950), '0.169080000', '0.211350000'],
    'docs example 2' => [usageOf(115, 1_530, 6_450, 8_000), '0.373875000', '0.467343750'],
    'all 0' => [usageOf(0, 0, 0, 0), '0.000000000', '0.000000000'],
    'extra usage key' => [usageOf(41, 0, 3_300, 2_950) + ['total_tokens' => 6_291], '0.169080000', '0.211350000'],
]);

it('rounds the user charge half up to the nanodollar when the markup leaves a remainder', function (array $usage, array $rates, string $provider, string $user) {
    $cost = costOf($usage, $rates);

    expect($cost->providerCost->toDecimal())->toBe($provider)
        ->and($cost->userCharge->toDecimal())->toBe($user);
})->with([
    // 2,951 × 12,510 = 36,917,010; × 5 / 4 = 46,146,262.5, rounded up.
    'a half nanodollar rounds up' => [usageOf(41, 0, 3_300, 2_951), ['reasoning_tokens' => '12.51'], '0.169122010', '0.211402513'],
    // 1 × 5,001 × 5 / 4 = 6,251.25, rounded down.
    'a quarter nanodollar rounds down' => [usageOf(1, 0, 0, 0), ['input_text_tokens' => '5.001'], '0.000005001', '0.000006251'],
    // 1 × 5,003 × 5 / 4 = 6,253.75, rounded up.
    'three quarters round up' => [usageOf(1, 0, 0, 0), ['input_text_tokens' => '5.003'], '0.000005003', '0.000006254'],
]);

it('returns the provider cost per token type', function () {
    $cost = costOf(usageOf(115, 1_530, 6_450, 8_000));

    expect(array_map(fn ($line) => $line->toDecimal(), $cost->lines))->toBe([
        'input_text_tokens' => '0.000575000',
        'input_image_tokens' => '0.015300000',
        'output_tokens' => '0.258000000',
        'reasoning_tokens' => '0.100000000',
    ]);

    $sum = array_sum(array_map(fn ($line) => $line->nanos(), $cost->lines));
    expect($sum)->toBe($cost->providerCost->nanos());
});

it('loads a rate as nanodollars per token', function (array $rates, TokenType $type, int $nanos) {
    expect(Rates::fromArray(docsRates($rates))->perTokenNanos($type))->toBe($nanos);
})->with([
    'docs reasoning rate' => [[], TokenType::Reasoning, 12_500],
    'docs text rate' => [[], TokenType::InputText, 5_000],
    '"12.51": not a multiple of 4' => [['reasoning_tokens' => '12.51'], TokenType::Reasoning, 12_510],
    '"0"' => [['output_tokens' => '0'], TokenType::Output, 0],
    '"0.00"' => [['output_tokens' => '0.00'], TokenType::Output, 0],
    'extra rate key' => [['video_tokens' => '1.00'], TokenType::Output, 40_000],
]);

it('refuses a rate it cannot charge exactly', function (array $rates) {
    expect(fn () => Rates::fromArray($rates))->toThrow(InvalidRateException::class);
})->with([
    '"12.5005": not a whole number of nanos' => [docsRates(['reasoning_tokens' => '12.5005'])],
    'negative' => [docsRates(['output_tokens' => '-40.00'])],
    'negative zero' => [docsRates(['output_tokens' => '-0.00'])],
    'int' => [docsRates(['input_text_tokens' => 5])],
    'float' => [docsRates(['input_text_tokens' => 5.0])],
    'null' => [docsRates(['input_text_tokens' => null])],
    'malformed' => [docsRates(['input_text_tokens' => 'abc'])],
    'more than 9 places' => [docsRates(['input_text_tokens' => '5.0000000000'])],
    'past the range of Money' => [docsRates(['input_text_tokens' => '99999999999.00'])],
    'missing key' => [array_diff_key(docsRates(), ['input_image_tokens' => true])],
]);

it('says why Money refused a rate', function (mixed $rate, string $message) {
    expect(fn () => Rates::fromArray(docsRates(['input_text_tokens' => $rate])))
        ->toThrow(fn (InvalidRateException $e) => expect($e->getMessage())->toBe($message));
})->with([
    'malformed' => ['abc', 'The rate "input_text_tokens" of "abc" is refused: it is not a decimal string with at most 9 decimal places.'],
    'int' => [5, 'The rate "input_text_tokens" of int is refused: it is not a decimal string with at most 9 decimal places.'],
    'too many decimal places' => ['5.0000000000', 'The rate "input_text_tokens" of "5.0000000000" is refused: it is not a decimal string with at most 9 decimal places.'],
    'past the range of Money' => ['99999999999.00', 'The rate "input_text_tokens" of "99999999999.00" is refused: it is past the range of Money.'],
]);

it('refuses a usage that is not a count of tokens', function (array $usage) {
    expect(fn () => Usage::fromArray($usage))->toThrow(InvalidArgumentException::class);
})->with([
    'missing' => [array_diff_key(usageOf(41, 0, 3_300, 2_950), ['reasoning_tokens' => true])],
    'null' => [usageOf(41, null, 3_300, 2_950)],
    'negative' => [usageOf(-1, 0, 3_300, 2_950)],
    'float' => [usageOf(41.0, 0, 3_300, 2_950)],
    'string' => [usageOf('41', 0, 3_300, 2_950)],
]);

it('throws an overflow past the range of int, never a float', function (array $usage) {
    expect(fn () => costOf($usage))->toThrow(OverflowException::class);
})->with([
    'tokens × rate' => [usageOf(0, 0, intdiv(PHP_INT_MAX, 40_000) + 1, 0)],
    'sum of the lines' => [usageOf(0, 0, intdiv(PHP_INT_MAX, 40_000), intdiv(PHP_INT_MAX, 12_500))],
    'markup of the provider cost' => [usageOf(0, 0, intdiv(PHP_INT_MAX, 40_000), 0)],
]);
