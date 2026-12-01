<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Enums\Pricing\PriceSource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PriceList;
use App\Pricing\PricingCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const RETRY_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => RETRY_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake([RETRY_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);
});

/** A generation of the user that failed with internal_error. */
function retrySource(User $user): Generation
{
    return Generation::factory()->for($user)->failed()->create([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png', 'https://example.com/light.png'],
    ]);
}

test('a retry of an internal_error failure saves one pending copy with a fresh estimate and dispatches it', function () {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);

    $this->actingAs($user)->post(route('generations.retry', $source))->assertRedirect(route('history'));

    $copy = Generation::query()->where('retry_of_id', $source->id)->sole();
    $estimate = app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        2,
    );

    expect($copy->id)->not->toBe($source->id)
        ->and($copy->user_id)->toBe($user->id)
        ->and($copy->status)->toBe(GenerationStatus::Pending)
        ->and($copy->prompt)->toBe($source->prompt)
        ->and($copy->size)->toBe(GenerationSize::Landscape)
        ->and($copy->quality)->toBe(GenerationQuality::High)
        ->and($copy->reference_images)->toBe(['https://example.com/style.png', 'https://example.com/light.png'])
        ->and($copy->pixelforge_id)->toBeNull()
        ->and($copy->error_code)->toBeNull()
        ->and($copy->estimate_min->nanos())->toBe($estimate->userMin->nanos())
        ->and($copy->estimate_max->nanos())->toBe($estimate->userMax->nanos())
        ->and($source->fresh()?->status)->toBe(GenerationStatus::Failed);

    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $copy->id && $job->afterCommit === true);
    Queue::assertPushed(SubmitGeneration::class, 1);
});

test('two retries of one row make one copy and dispatch one job', function () {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);

    $this->actingAs($user)->post(route('generations.retry', $source))->assertRedirect(route('history'));
    $this->actingAs($user)->post(route('generations.retry', $source))->assertRedirect(route('history'));

    expect(Generation::query()->where('retry_of_id', $source->id)->count())->toBe(1)
        ->and(Generation::query()->count())->toBe(2);
    Queue::assertPushed(SubmitGeneration::class, 1);
});

test('a concurrent second retry that hits the unique index makes no row and dispatches no job', function () {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);
    // The first click has saved its copy, but the second request read the source before it.
    $first = Generation::factory()->for($user)->create(['retry_of_id' => $source->id]);

    $this->actingAs($user)->post(route('generations.retry', $source))->assertRedirect(route('history'));

    expect(Generation::query()->where('retry_of_id', $source->id)->sole()->id)->toBe($first->id)
        ->and(Generation::query()->count())->toBe(2);
    Queue::assertNothingPushed();
});

test('the unique index allows one copy per source row', function () {
    $source = retrySource(User::factory()->withCredits()->create());
    Generation::factory()->for($source->user)->create(['retry_of_id' => $source->id]);

    expect(fn () => DB::transaction(fn () => Generation::factory()->for($source->user)->create(['retry_of_id' => $source->id])))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a row in another status or with another code gets 409 and makes no row', function (string $state, array $attributes) {
    $user = User::factory()->withCredits()->create();
    $source = Generation::factory()->for($user)->{$state}()->create($attributes);

    $this->actingAs($user)->post(route('generations.retry', $source))->assertConflict();

    expect(Generation::query()->count())->toBe(1);
    Queue::assertNothingPushed();
})->with([
    'pending' => ['pending', []],
    'queued' => ['queued', []],
    'processing' => ['processing', []],
    'succeeded' => ['succeeded', []],
    'rejected' => ['rejected', []],
    'rejected internal_error' => ['rejected', ['error_code' => 'internal_error']],
    'failed generation_failed' => ['failed', ['error_code' => 'generation_failed']],
    'failed no code' => ['failed', ['error_code' => null]],
]);

test('a retry of the row of another user is denied by the view policy and makes no row', function () {
    $source = retrySource(User::factory()->withCredits()->create());

    $this->actingAs(User::factory()->withCredits()->create())->post(route('generations.retry', $source))->assertNotFound();

    expect(Generation::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('a guest is redirected to the login page', function () {
    $source = retrySource(User::factory()->withCredits()->create());

    $this->post(route('generations.retry', $source))->assertRedirect(route('login'));

    expect(Generation::query()->count())->toBe(1);
});

test('the History row of the source can retry until it has its copy', function () {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);

    $canRetry = function () use ($user, $source): ?bool {
        // Newest first: the source is the last row, after its copy.
        $rows = $this->actingAs($user)->get(route('history'))->assertOk()->viewData('page')['props']['generations']['data'];
        $row = end($rows);

        expect($row['id'] ?? null)->toBe($source->id);

        return $row['failure']['can_retry'] ?? null;
    };

    expect($canRetry())->toBeTrue();

    $this->travel(1)->minutes();
    $this->actingAs($user)->post(route('generations.retry', $source));

    expect($canRetry())->toBeFalse();
});

test('the detail page of the source can retry until it has its copy', function () {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);

    $canRetry = fn (): ?bool => $this->actingAs($user)->get(route('generations.show', $source))
        ->assertOk()->viewData('page')['props']['generation']['failure']['can_retry'] ?? null;

    expect($canRetry())->toBeTrue();

    $this->actingAs($user)->post(route('generations.retry', $source));

    expect($canRetry())->toBeFalse();
});

/**
 * The cost of "Try again" on a retrySource row: the estimate of its copy at the current prices,
 * as the server formats it (ADR 0004), with the source of the prices that the page reads.
 *
 * @return array{min: string, max: string, min_exact: string, max_exact: string, source: string}
 */
function retryCostNow(PriceSource $source = PriceSource::Fresh): array
{
    $estimate = retrySourceEstimateNow();

    return [
        'min' => $estimate->userMin->format(),
        'max' => $estimate->userMax->format(),
        'min_exact' => $estimate->userMin->formatFull(),
        'max_exact' => $estimate->userMax->formatFull(),
        'source' => $source->value,
    ];
}

function retrySourceEstimateNow(): Estimate
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        2,
    );
}

test('History reads the price list once for all the rows that can retry, not once per row', function () {
    $user = User::factory()->withCredits()->create();
    $sources = collect(range(1, 3))->map(fn () => retrySource($user));
    $cost = retryCostNow();
    $reads = 0;
    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$reads): void {
        $reads += $event->key === 'pixelforge.pricing.last_good' ? 1 : 0;
    });

    $rows = $this->actingAs($user)->get(route('history'))->assertOk()->viewData('page')['props']['generations']['data'];

    expect($reads)->toBe(1)
        ->and(array_column($rows, 'id'))->toEqualCanonicalizing($sources->pluck('id')->all())
        ->and(array_map(fn (array $row) => $row['failure']['retry_estimate'], $rows))->each->toBe($cost);
    // Only the fetch of retryCostNow: History makes none.
    Http::assertSentCount(1);
});

test('History and the detail page make no Pixelforge call for the cost of Try again once the price list is past its TTL', function (bool $detail) {
    $user = User::factory()->withCredits()->create();
    $source = retrySource($user);
    $cost = retryCostNow(PriceSource::Stale);
    $this->travel(config()->integer('services.pixelforge.pricing_ttl') + 1)->seconds();

    $failure = $detail
        ? $this->actingAs($user)->get(route('generations.show', $source))->assertOk()->viewData('page')['props']['generation']['failure']
        : $this->actingAs($user)->get(route('history'))->assertOk()->viewData('page')['props']['generations']['data'][0]['failure'];

    expect($failure['can_retry'] ?? null)->toBeTrue()
        ->and($failure['retry_estimate'] ?? null)->toBe($cost);
    // Only the fetch of retryCostNow, before the TTL: the page does not fetch the aged price list.
    Http::assertSentCount(1);
})->with([
    'History' => false,
    'detail page' => true,
]);

test('the History row and the detail page show the cost of Try again at the current prices, and the retry stores it', function () {
    $user = User::factory()->withCredits()->create();
    // The source was estimated before Pixelforge raised the output rate to the one of the fixture.
    $older = pixelforgeFixture('pricing');
    $older['rates']['output_tokens'] = '20.00';
    $old = app(CostEstimator::class)->estimate(
        PriceList::fromArray($older, PriceSource::Fresh, CarbonImmutable::now()),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        2,
    );
    $source = retrySource($user);
    $source->forceFill(['estimate_min' => $old->userMin, 'estimate_max' => $old->userMax])->save();
    $cost = retryCostNow();

    $row = $this->actingAs($user)->get(route('history'))->assertOk()->viewData('page')['props']['generations']['data'][0];
    $detail = $this->actingAs($user)->get(route('generations.show', $source))->assertOk()->viewData('page')['props']['generation'];

    expect($row['failure']['retry_estimate'])->toBe($cost)
        ->and($detail['failure']['retry_estimate'])->toBe($cost)
        ->and(Arr::except($cost, 'source'))->not->toBe($row['estimate'])
        ->and($row['estimate']['max_exact'])->toBe($old->userMax->formatFull());

    $this->actingAs($user)->post(route('generations.retry', $source))->assertRedirect(route('history'));

    $copy = Generation::query()->where('retry_of_id', $source->id)->sole();

    expect($copy->estimate_min->formatFull())->toBe($cost['min_exact'])
        ->and($copy->estimate_max->formatFull())->toBe($cost['max_exact']);
    Http::assertSentCount(1);
});
