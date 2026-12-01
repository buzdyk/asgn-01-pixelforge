<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\TokenType;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PricingCatalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const ESTIMATE_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => ESTIMATE_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
});

/**
 * The fields of a valid estimate.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function estimateInput(array $overrides = []): array
{
    return array_replace([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_image_count' => 1,
    ], $overrides);
}

/** The estimate of estimateInput() with the price list that the catalog has now. */
function inputEstimate(): Estimate
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        1,
    );
}

function fakeFreshPricing(): void
{
    Http::fake([ESTIMATE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);
}

/** The nanodollars of a formatFull() string such as "$0.058256250". */
function exactNanos(string $exact): int
{
    return Money::parse(str_replace('$', '', $exact))->nanos();
}

/**
 * Each key of a decoded JSON value, at any depth.
 *
 * @return list<string>
 */
function keysOf(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $child) {
        $keys = [...$keys, ...(is_string($key) ? [$key] : []), ...keysOf($child)];
    }

    return $keys;
}

test('a valid input gets the user range, its source and the 4 parts in TokenType order', function () {
    fakeFreshPricing();

    $response = $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput())
        ->assertOk();

    $estimate = inputEstimate();

    $response->assertExactJson([
        'min' => $estimate->userMin->format(),
        'max' => $estimate->userMax->format(),
        'min_exact' => $estimate->userMin->formatFull(),
        'max_exact' => $estimate->userMax->formatFull(),
        'source' => 'fresh',
        'affordable' => true,
        'parts' => array_map(fn (TokenType $type) => [
            'type' => $type->value,
            'min' => $estimate->userMinParts[$type->value]->format(),
            'max' => $estimate->userMaxParts[$type->value]->format(),
            'min_exact' => $estimate->userMinParts[$type->value]->formatFull(),
            'max_exact' => $estimate->userMaxParts[$type->value]->formatFull(),
        ], TokenType::cases()),
    ]);

    expect($response->json('min'))->not->toBe($response->json('max'));
    Http::assertSentCount(1);
});

test('the estimate is what the submit stores for the same input and the same price list', function () {
    fakeFreshPricing();
    $user = User::factory()->withCredits()->create();

    $estimate = $this->actingAs($user)
        ->postJson(route('generations.estimate'), estimateInput())
        ->assertOk();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            ...array_diff_key(estimateInput(), ['reference_image_count' => true]),
            'reference_images' => ['https://example.com/style.png'],
        ])
        ->assertRedirect(route('history'));

    $generation = Generation::query()->sole();

    expect($estimate->json('min'))->toBe($generation->estimate_min->format())
        ->and($estimate->json('max'))->toBe($generation->estimate_max->format())
        ->and($estimate->json('min_exact'))->toBe($generation->estimate_min->formatFull())
        ->and($estimate->json('max_exact'))->toBe($generation->estimate_max->formatFull());
});

test('the part mins add up to the min and the part maxes to the max, in nanodollars', function () {
    fakeFreshPricing();

    $response = $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput(['reference_image_count' => 4]))
        ->assertOk();

    /** @var list<array{min_exact: string, max_exact: string}> $parts */
    $parts = $response->json('parts');

    expect(array_sum(array_map(fn (array $part) => exactNanos($part['min_exact']), $parts)))->toBe(exactNanos($response->json('min_exact')))
        ->and(array_sum(array_map(fn (array $part) => exactNanos($part['max_exact']), $parts)))->toBe(exactNanos($response->json('max_exact')));
});

test('the response has no provider cost and no rate', function () {
    fakeFreshPricing();

    $response = $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput())
        ->assertOk();

    $estimate = inputEstimate();
    $body = (string) $response->getContent();

    expect(array_filter(keysOf($response->json()), fn (string $key) => str_contains($key, 'provider') || str_contains($key, 'rate')))->toBe([])
        ->and($body)->not->toContain($estimate->providerMin->formatFull())
        ->and($body)->not->toContain($estimate->providerMax->formatFull())
        ->and($body)->not->toContain(Money::parse((string) pixelforgeFixture('pricing')['rates']['output_tokens'])->formatFull());
});

test('an empty prompt gets a range with a text part of $0.00', function (?string $prompt) {
    fakeFreshPricing();

    $response = $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput(['prompt' => $prompt]))
        ->assertOk();

    expect($response->json('parts.0'))->toBe([
        'type' => 'input_text_tokens',
        'min' => '$0.00',
        'max' => '$0.00',
        'min_exact' => '$0.000000000',
        'max_exact' => '$0.000000000',
    ]);
})->with([
    'an empty string' => [''],
    'null' => [null],
]);

test('an invalid input gets 422 with the rule messages of the submit', function (array $input, string $field, string $message) {
    $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), $input)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $message]);

    Http::assertNothingSent();
})->with([
    'a prompt over 4000 characters' => [estimateInput(['prompt' => str_repeat('a', 4001)]), 'prompt', 'The prompt can be at most 4,000 characters.'],
    'an unknown size' => [estimateInput(['size' => '512x512']), 'size', 'The selected size is invalid.'],
    'an unknown quality' => [estimateInput(['quality' => 'ultra']), 'quality', 'The selected quality is invalid.'],
    'a count below 0' => [estimateInput(['reference_image_count' => -1]), 'reference_image_count', 'The count of reference images must be a whole number from 0 to 4.'],
    'a count over 4' => [estimateInput(['reference_image_count' => 5]), 'reference_image_count', 'Add at most 4 reference images.'],
    'no count' => [array_diff_key(estimateInput(), ['reference_image_count' => true]), 'reference_image_count', 'The count of reference images must be a whole number from 0 to 4.'],
]);

test('a guest gets 401', function () {
    $this->postJson(route('generations.estimate'), estimateInput())->assertUnauthorized();

    Http::assertNothingSent();
});

test('a user over 120 estimates a minute gets 429, and another user does not', function () {
    fakeFreshPricing();
    $user = User::factory()->withCredits()->create();

    for ($i = 0; $i < 120; $i++) {
        $this->actingAs($user)->postJson(route('generations.estimate'), estimateInput())->assertOk();
    }

    $this->actingAs($user)->postJson(route('generations.estimate'), estimateInput())->assertTooManyRequests();
    $this->actingAs(User::factory()->withCredits()->create())->postJson(route('generations.estimate'), estimateInput())->assertOk();
});

test('a down Pixelforge gets the stale list when one was fetched before', function () {
    Http::fake([ESTIMATE_PIXELFORGE_BASE.'/pricing' => Http::sequence()
        ->push(pixelforgeFixture('pricing'))
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)]);
    $user = User::factory()->withCredits()->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), estimateInput())->assertOk()->assertJsonPath('source', 'fresh');
    $this->travel(2)->hours();

    $this->actingAs($user)->postJson(route('generations.estimate'), estimateInput())
        ->assertOk()
        ->assertJsonPath('source', 'stale')
        ->assertJsonPath('min', inputEstimate()->userMin->format());
    Http::assertSentCount(2);
});

test('a down Pixelforge gets the fallback list when no fetch has succeeded', function () {
    Http::fake([ESTIMATE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429)]);

    $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput())
        ->assertOk()
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('min', inputEstimate()->userMin->format());
});

test('a Pixelforge that is not configured gets the fallback list', function () {
    config(['services.pixelforge.api_key' => null]);
    Http::fake();

    $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.estimate'), estimateInput())
        ->assertOk()
        ->assertJsonPath('source', 'fallback');

    Http::assertNothingSent();
});
