<?php

use App\Pricing\BreakdownLine;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\Usage;
use App\Pricing\UserCostBreakdown;

/** The provider rates of ADR 0002, USD per 1M tokens. */
const BREAKDOWN_RATES = [
    'input_text_tokens' => '5.00',
    'input_image_tokens' => '10.00',
    'output_tokens' => '40.00',
    'reasoning_tokens' => '12.50',
];

/**
 * @return array<string, int>
 */
function breakdownUsage(int $text, int $image, int $output, int $reasoning): array
{
    return [
        'input_text_tokens' => $text,
        'input_image_tokens' => $image,
        'output_tokens' => $output,
        'reasoning_tokens' => $reasoning,
    ];
}

/**
 * @param  array<string, int>  $usage
 * @return list<BreakdownLine>
 */
function breakdownOf(array $usage): array
{
    return (new UserCostBreakdown)->lines(Usage::fromArray($usage), Rates::fromArray(BREAKDOWN_RATES));
}

it('turns the usage into lines of tokens × the user rate', function (array $usage, array $expected) {
    $lines = array_map(fn (BreakdownLine $line) => [
        $line->type->value,
        $line->tokens,
        $line->ratePerMillion->toDecimal(),
        $line->amount->toDecimal(),
    ], breakdownOf($usage));

    expect($lines)->toBe($expected);
})->with([
    'docs example 1' => [breakdownUsage(41, 0, 3_300, 2_950), [
        ['input_text_tokens', 41, '6.250000000', '0.000256250'],
        ['input_image_tokens', 0, '12.500000000', '0.000000000'],
        ['output_tokens', 3_300, '50.000000000', '0.165000000'],
        ['reasoning_tokens', 2_950, '15.625000000', '0.046093750'],
    ]],
    'docs example 2' => [breakdownUsage(115, 1_530, 6_450, 8_000), [
        ['input_text_tokens', 115, '6.250000000', '0.000718750'],
        ['input_image_tokens', 1_530, '12.500000000', '0.019125000'],
        ['output_tokens', 6_450, '50.000000000', '0.322500000'],
        ['reasoning_tokens', 8_000, '15.625000000', '0.125000000'],
    ]],
    'one token each' => [breakdownUsage(1, 1, 1, 1), [
        ['input_text_tokens', 1, '6.250000000', '0.000006250'],
        ['input_image_tokens', 1, '12.500000000', '0.000012500'],
        ['output_tokens', 1, '50.000000000', '0.000050000'],
        ['reasoning_tokens', 1, '15.625000000', '0.000015625'],
    ]],
    'all 0' => [breakdownUsage(0, 0, 0, 0), [
        ['input_text_tokens', 0, '6.250000000', '0.000000000'],
        ['input_image_tokens', 0, '12.500000000', '0.000000000'],
        ['output_tokens', 0, '50.000000000', '0.000000000'],
        ['reasoning_tokens', 0, '15.625000000', '0.000000000'],
    ]],
]);

it('sums the lines to the user charge in nanos, exactly', function (array $usage, int $userChargeNanos) {
    $sum = array_sum(array_map(fn (BreakdownLine $line) => $line->amount->nanos(), breakdownOf($usage)));
    $charge = (new CostCalculator)->calculate(Usage::fromArray($usage), Rates::fromArray(BREAKDOWN_RATES))->userCharge;

    expect($sum)->toBe($userChargeNanos)
        ->and($charge->nanos())->toBe($userChargeNanos);
})->with([
    'docs example 1' => [breakdownUsage(41, 0, 3_300, 2_950), 211_350_000],
    'docs example 2' => [breakdownUsage(115, 1_530, 6_450, 8_000), 467_343_750],
    'odd counts' => [breakdownUsage(7, 3, 1, 9), 271_875],
    'the factory generation' => [breakdownUsage(12, 765, 6_450, 3_184), 381_887_500],
]);

it('sums the lines to the user charge when the markup of a rate leaves a remainder', function () {
    $usage = Usage::fromArray(breakdownUsage(12, 765, 6_450, 3_185));
    $rates = Rates::fromArray(['reasoning_tokens' => '12.51'] + BREAKDOWN_RATES);

    $lines = (new UserCostBreakdown)->lines($usage, $rates);
    $sum = array_sum(array_map(fn (BreakdownLine $line) => $line->amount->nanos(), $lines));
    $charge = (new CostCalculator)->calculate($usage, $rates)->userCharge;

    expect($lines[3]->ratePerMillion->toDecimal())->toBe('15.637500000')
        ->and($lines[3]->amount->toDecimal())->toBe('0.049805438')
        ->and($sum)->toBe($charge->nanos())
        ->and($charge->nanos())->toBe(381_942_938);
});

it('shows the user rates of ADR 0002 per 1M tokens', function () {
    expect(array_map(fn (BreakdownLine $line) => $line->ratePerMillion->format(), breakdownOf(breakdownUsage(0, 0, 0, 0))))
        ->toBe(['$6.25', '$12.50', '$50.00', '$15.625']);
});

it('throws an overflow past the range of int, never a float', function () {
    expect(fn () => breakdownOf(breakdownUsage(0, 0, intdiv(PHP_INT_MAX, 50_000) + 1, 0)))->toThrow(OverflowException::class);
});
