<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\PriceSource;
use App\Enums\Pricing\TokenType;
use App\Money\Money;
use App\Pricing\CostCalculator;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PriceList;
use App\Pricing\TokenRange;
use Carbon\CarbonImmutable;

// The price list is the bundled fallback unless a test says otherwise.

/**
 * @return array<string, mixed>
 */
function fallbackPricing(): array
{
    $response = json_decode((string) file_get_contents(resource_path('pixelforge/pricing-fallback.json')), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($response));

    return $response;
}

function fallbackPriceList(): PriceList
{
    return PriceList::fromArray(fallbackPricing(), PriceSource::Fallback, null);
}

function estimateOf(
    string $prompt,
    GenerationSize $size = GenerationSize::Square,
    GenerationQuality $quality = GenerationQuality::Medium,
    int $referenceImageCount = 0,
    ?PriceList $prices = null,
): Estimate {
    return (new CostEstimator)->estimate($prices ?? fallbackPriceList(), $prompt, $size, $quality, $referenceImageCount);
}

/**
 * Each token range as [min, max], keyed by TokenType value.
 *
 * @return array<string, array{int, int}>
 */
function tokenRanges(Estimate $estimate): array
{
    return array_map(fn (TokenRange $range) => [$range->min, $range->max], $estimate->tokens);
}

/**
 * The invariants of every estimate: the user ends are the markup of the provider ends, and
 * each min is at most its max.
 */
function expectConsistent(Estimate $estimate): void
{
    expect($estimate->userMin->equals(CostCalculator::markUp($estimate->providerMin)))->toBeTrue()
        ->and($estimate->userMax->equals(CostCalculator::markUp($estimate->providerMax)))->toBeTrue()
        ->and($estimate->providerMin->compare($estimate->providerMax))->toBeLessThanOrEqual(0)
        ->and($estimate->userMin->compare($estimate->userMax))->toBeLessThanOrEqual(0);

    foreach ($estimate->tokens as $range) {
        expect($range->min)->toBeLessThanOrEqual($range->max);
    }
}

it('estimates the contract example', function () {
    $estimate = estimateOf(str_repeat('a', 100));

    expect(tokenRanges($estimate))->toBe([
        TokenType::InputText->value => [21, 29],
        TokenType::InputImage->value => [0, 0],
        TokenType::Output->value => [1_100, 1_100],
        TokenType::Reasoning->value => [200, 2_000],
    ])
        ->and($estimate->providerMin->nanos())->toBe(46_605_000)
        ->and($estimate->providerMax->nanos())->toBe(69_145_000)
        ->and($estimate->userMin->nanos())->toBe(58_256_250)
        ->and($estimate->userMax->nanos())->toBe(86_431_250)
        ->and($estimate->source)->toBe(PriceSource::Fallback);

    expectConsistent($estimate);
});

it('estimates each quality and size', function (GenerationQuality $quality, GenerationSize $size, int $output, array $provider, array $user) {
    $estimate = estimateOf(str_repeat('a', 100), $size, $quality);

    expect($estimate->tokens[TokenType::Output->value]->min)->toBe($output)
        ->and($estimate->tokens[TokenType::Output->value]->max)->toBe($output)
        ->and([$estimate->providerMin->nanos(), $estimate->providerMax->nanos()])->toBe($provider)
        ->and([$estimate->userMin->nanos(), $estimate->userMax->nanos()])->toBe($user);

    expectConsistent($estimate);
})->with([
    'low 1024x1024' => [GenerationQuality::Low, GenerationSize::Square, 280, [11_305_000, 17_595_000], [14_131_250, 21_993_750]],
    'low 1536x1024' => [GenerationQuality::Low, GenerationSize::Landscape, 420, [16_905_000, 23_195_000], [21_131_250, 28_993_750]],
    'low 1024x1536' => [GenerationQuality::Low, GenerationSize::Portrait, 420, [16_905_000, 23_195_000], [21_131_250, 28_993_750]],
    'medium 1024x1024' => [GenerationQuality::Medium, GenerationSize::Square, 1_100, [46_605_000, 69_145_000], [58_256_250, 86_431_250]],
    'medium 1536x1024' => [GenerationQuality::Medium, GenerationSize::Landscape, 1_650, [68_605_000, 91_145_000], [85_756_250, 113_931_250]],
    'medium 1024x1536' => [GenerationQuality::Medium, GenerationSize::Portrait, 1_650, [68_605_000, 91_145_000], [85_756_250, 113_931_250]],
    'high 1024x1024' => [GenerationQuality::High, GenerationSize::Square, 4_300, [184_605_000, 272_145_000], [230_756_250, 340_181_250]],
    'high 1536x1024' => [GenerationQuality::High, GenerationSize::Landscape, 6_450, [270_605_000, 358_145_000], [338_256_250, 447_681_250]],
    'high 1024x1536' => [GenerationQuality::High, GenerationSize::Portrait, 6_450, [270_605_000, 358_145_000], [338_256_250, 447_681_250]],
]);

/**
 * Each part as [min, max] in nanodollars, keyed by TokenType value.
 *
 * @return array<string, array{int, int}>
 */
function userParts(Estimate $estimate): array
{
    $parts = [];

    foreach ($estimate->userMinParts as $type => $min) {
        $parts[$type] = [$min->nanos(), $estimate->userMaxParts[$type]->nanos()];
    }

    return $parts;
}

function sumOf(Money ...$amounts): int
{
    return array_reduce($amounts, fn (Money $sum, Money $amount) => $sum->add($amount), Money::zero())->nanos();
}

// The rates of ADR 0002: text 5,000, image 10,000, output 40,000, reasoning 12,500 nanodollars
// per token. Each part is the token count times the rate, times 5/4.
it('estimates the user amount of each part, and the parts add up to the totals', function (string $prompt, GenerationSize $size, GenerationQuality $quality, int $referenceImageCount, array $parts, array $user) {
    $estimate = estimateOf($prompt, $size, $quality, $referenceImageCount);

    expect(array_keys($estimate->userMinParts))->toBe(array_column(TokenType::cases(), 'value'))
        ->and(array_keys($estimate->userMaxParts))->toBe(array_column(TokenType::cases(), 'value'))
        ->and(userParts($estimate))->toBe($parts)
        ->and(sumOf(...array_values($estimate->userMinParts)))->toBe($estimate->userMin->nanos())
        ->and(sumOf(...array_values($estimate->userMaxParts)))->toBe($estimate->userMax->nanos())
        ->and([$estimate->userMin->nanos(), $estimate->userMax->nanos()])->toBe($user);

    expectConsistent($estimate);
})->with([
    'the contract example' => [str_repeat('a', 100), GenerationSize::Square, GenerationQuality::Medium, 0, [
        TokenType::InputText->value => [131_250, 181_250],
        TokenType::InputImage->value => [0, 0],
        TokenType::Output->value => [55_000_000, 55_000_000],
        TokenType::Reasoning->value => [3_125_000, 31_250_000],
    ], [58_256_250, 86_431_250]],
    'high 1536x1024 with 4 refs' => [str_repeat('a', 100), GenerationSize::Landscape, GenerationQuality::High, 4, [
        TokenType::InputText->value => [131_250, 181_250],
        TokenType::InputImage->value => [38_250_000, 38_250_000],
        TokenType::Output->value => [322_500_000, 322_500_000],
        TokenType::Reasoning->value => [15_625_000, 125_000_000],
    ], [376_506_250, 485_931_250]],
    'low 1024x1024 with an empty prompt' => ['', GenerationSize::Square, GenerationQuality::Low, 0, [
        TokenType::InputText->value => [0, 0],
        TokenType::InputImage->value => [0, 0],
        TokenType::Output->value => [14_000_000, 14_000_000],
        TokenType::Reasoning->value => [0, 7_812_500],
    ], [14_000_000, 21_812_500]],
]);

it('estimates the text tokens from characters, not bytes', function (string $prompt, array $text) {
    $estimate = estimateOf($prompt);

    expect(tokenRanges($estimate)[TokenType::InputText->value])->toBe($text);

    expectConsistent($estimate);
})->with([
    '5 emoji, 20 bytes' => ['🎨🎨🎨🎨🎨', [1, 3]],
    'empty prompt' => ['', [0, 0]],
    '100 ASCII chars' => [str_repeat('a', 100), [21, 29]],
]);

it('estimates the reference image tokens', function (int $count, int $tokens) {
    $estimate = estimateOf(str_repeat('a', 100), referenceImageCount: $count);

    expect(tokenRanges($estimate)[TokenType::InputImage->value])->toBe([$tokens, $tokens]);

    expectConsistent($estimate);
})->with([
    '0 refs' => [0, 0],
    '4 refs' => [4, 3_060],
]);

it('takes every number from the price list', function () {
    $response = array_replace_recursive(fallbackPricing(), [
        'rates' => [
            'input_text_tokens' => '1.00',
            'input_image_tokens' => '2.00',
            'output_tokens' => '8.00',
            'reasoning_tokens' => '4.00',
        ],
        'tokens' => [
            'characters_per_text_token' => 3,
            'text_token_variance' => 0.2,
            'per_reference_image' => 100,
            'output' => ['medium' => ['1024x1024' => 500]],
            'reasoning' => ['medium' => ['min' => 10, 'max' => 20]],
        ],
    ]);
    $prices = PriceList::fromArray($response, PriceSource::Fresh, CarbonImmutable::parse('2026-12-01T09:00:00Z'));

    $estimate = estimateOf(str_repeat('a', 100), referenceImageCount: 2, prices: $prices);

    // 100 / 3 -> 34; 34 * 0.8 -> 27; 34 * 1.2 -> 41.
    expect(tokenRanges($estimate))->toBe([
        TokenType::InputText->value => [27, 41],
        TokenType::InputImage->value => [200, 200],
        TokenType::Output->value => [500, 500],
        TokenType::Reasoning->value => [10, 20],
    ])
        ->and($estimate->providerMin->nanos())->toBe(4_467_000)
        ->and($estimate->providerMax->nanos())->toBe(4_521_000)
        ->and($estimate->userMin->nanos())->toBe(5_583_750)
        ->and($estimate->userMax->nanos())->toBe(5_651_250)
        ->and($estimate->source)->toBe(PriceSource::Fresh);

    expectConsistent($estimate);
});

it('refuses a bad input', function (string $prompt, int $referenceImageCount, string $message) {
    expect(fn () => estimateOf($prompt, referenceImageCount: $referenceImageCount))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'negative reference count' => ['a cat', -1, 'The reference image count must be 0 or more, got -1.'],
    'prompt not valid UTF-8' => ["a cat \xff", 0, 'The prompt is not valid UTF-8.'],
    'reference count past the int range' => ['a cat', PHP_INT_MAX, 'is too large to estimate'],
    'reference count past the money range' => ['a cat', 10 ** 12, 'The inputs are too large to estimate.'],
]);
