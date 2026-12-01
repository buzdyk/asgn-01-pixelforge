<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PricingCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const STORE_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => STORE_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
});

/**
 * The fields of a valid submit.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function submitInput(array $overrides = []): array
{
    return array_replace([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
    ], $overrides);
}

/** The estimate of submitInput() with the price list that the catalog has now. */
function submitEstimate(): Estimate
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        1,
    );
}

test('a valid submit saves a pending row with a server estimate, dispatches the job after commit and redirects', function () {
    Http::fake([STORE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);
    $user = User::factory()->withCredits()->create();

    $response = $this->actingAs($user)->post(route('generations.store'), submitInput([
        'estimate_min' => '0.000000001',
        'estimate_max' => '0.000000001',
    ]));

    $response->assertRedirect(route('history'));

    $generation = Generation::query()->sole();
    $estimate = submitEstimate();

    expect($generation->user_id)->toBe($user->id)
        ->and($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->prompt)->toBe('A lighthouse on a cliff at dawn, oil painting')
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->quality)->toBe(GenerationQuality::High)
        ->and($generation->reference_images)->toBe(['https://example.com/style.png'])
        ->and($generation->pixelforge_id)->toBeNull()
        ->and($generation->estimate_min->nanos())->toBe($estimate->userMin->nanos())
        ->and($generation->estimate_max->nanos())->toBe($estimate->userMax->nanos())
        ->and($generation->estimate_min->nanos())->toBeGreaterThan(1);

    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id && $job->afterCommit === true);
    Queue::assertPushed(SubmitGeneration::class, 1);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/generations'));
});

test('a submit with no reference images saves an empty list', function () {
    Http::fake([STORE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    $this->actingAs(User::factory()->withCredits()->create())
        ->post(route('generations.store'), array_diff_key(submitInput(), ['reference_images' => true]))
        ->assertRedirect(route('history'));

    expect(Generation::query()->sole()->reference_images)->toBe([]);
});

test('the stored estimate uses the price list of the submit, not the one of the form', function () {
    $newer = pixelforgeFixture('pricing');
    $newer['rates']['output_tokens'] = '80.00';
    Http::fake([STORE_PIXELFORGE_BASE.'/pricing' => Http::sequence()
        ->push(pixelforgeFixture('pricing'))
        ->push($newer)]);

    $formEstimate = submitEstimate();
    $this->travel(config()->integer('services.pixelforge.pricing_ttl') + 1)->seconds();

    $this->actingAs(User::factory()->withCredits()->create())->post(route('generations.store'), submitInput())
        ->assertRedirect(route('history'));

    $generation = Generation::query()->sole();
    $submitEstimate = submitEstimate();

    expect($generation->estimate_min->nanos())->toBe($submitEstimate->userMin->nanos())
        ->and($generation->estimate_max->nanos())->toBe($submitEstimate->userMax->nanos())
        ->and($generation->estimate_max->nanos())->toBeGreaterThan($formEstimate->userMax->nanos());
    Http::assertSentCount(2);
});

test('an invalid submit saves no row and dispatches no job', function (array $input, string $field) {
    $this->actingAs(User::factory()->withCredits()->create())
        ->from(route('generate'))
        ->post(route('generations.store'), $input)
        ->assertRedirect(route('generate'))
        ->assertSessionHasErrors($field);

    expect(Generation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    'no prompt' => [submitInput(['prompt' => '']), 'prompt'],
    'a prompt over 4000 characters' => [submitInput(['prompt' => str_repeat('a', 4001)]), 'prompt'],
    'a prompt that is not a string' => [submitInput(['prompt' => ['a']]), 'prompt'],
    'no size' => [submitInput(['size' => null]), 'size'],
    'an unknown size' => [submitInput(['size' => '512x512']), 'size'],
    'no quality' => [submitInput(['quality' => null]), 'quality'],
    'an unknown quality' => [submitInput(['quality' => 'ultra']), 'quality'],
    'reference images that are not a list' => [submitInput(['reference_images' => 'https://example.com/a.png']), 'reference_images'],
    'five reference images' => [submitInput(['reference_images' => array_fill(0, 5, 'https://example.com/a.png')]), 'reference_images'],
    'a reference image that is not a URL' => [submitInput(['reference_images' => ['not a url']]), 'reference_images.0'],
    'a reference image that is not http' => [submitInput(['reference_images' => ['ftp://example.com/a.png']]), 'reference_images.0'],
    'an empty reference image' => [submitInput(['reference_images' => ['']]), 'reference_images.0'],
]);

test('a prompt of only whitespace goes back with the prompt message and keeps the input', function () {
    $this->actingAs(User::factory()->withCredits()->create())
        ->from(route('generate'))
        ->post(route('generations.store'), submitInput(['prompt' => "  \n\t  "]))
        ->assertRedirect(route('generate'))
        ->assertSessionHasErrors(['prompt' => 'Enter a prompt.'])
        ->assertSessionHasInput('size', '1536x1024');

    expect(Generation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a prompt of exactly 4000 multibyte characters is accepted', function () {
    Http::fake([STORE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);
    $prompt = str_repeat('é', 3998).'🎨🎨';

    expect(mb_strlen($prompt))->toBe(4000)
        ->and(strlen($prompt))->toBeGreaterThan(4000);

    $this->actingAs(User::factory()->withCredits()->create())
        ->post(route('generations.store'), submitInput(['prompt' => $prompt]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('history'));

    expect(Generation::query()->sole()->prompt)->toBe($prompt);
});

test('a prompt of 4001 characters gets the length message', function () {
    $this->actingAs(User::factory()->withCredits()->create())
        ->from(route('generate'))
        ->post(route('generations.store'), submitInput(['prompt' => str_repeat('é', 4001)]))
        ->assertRedirect(route('generate'))
        ->assertSessionHasErrors(['prompt' => 'The prompt can be at most 4,000 characters.']);

    expect(Generation::query()->count())->toBe(0);
});

test('a bad reference image row gets the row message on its own index', function (string $url) {
    $this->actingAs(User::factory()->withCredits()->create())
        ->from(route('generate'))
        ->post(route('generations.store'), submitInput(['reference_images' => [
            'https://example.com/a.png',
            'https://example.com/b.png',
            $url,
        ]]))
        ->assertRedirect(route('generate'))
        ->assertSessionHasErrors(['reference_images.2' => 'Enter an http or https URL, or remove this row.'])
        ->assertSessionDoesntHaveErrors(['reference_images.0', 'reference_images.1']);

    expect(Generation::query()->count())->toBe(0);
})->with([
    'blank' => [''],
    'only spaces' => ['   '],
    'not a URL' => ['not a url'],
    'not http' => ['ftp://example.com/a.png'],
]);

test('an invalid JSON submit answers 422', function () {
    $this->actingAs(User::factory()->withCredits()->create())
        ->postJson(route('generations.store'), submitInput(['size' => '512x512']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('size');

    expect(Generation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a guest cannot submit', function () {
    $this->post(route('generations.store'), submitInput())->assertRedirect(route('login'));

    expect(Generation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});
