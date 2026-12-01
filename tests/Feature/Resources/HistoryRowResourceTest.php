<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Http\Resources\GenerationDetailResource;
use App\Http\Resources\HistoryRowResource;
use App\Models\Generation;
use App\Pixelforge\FailureMessage;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PricingCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

const RESOURCE_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

/**
 * The failure field of a row with this status, error code and stored error message.
 *
 * @return array<string, mixed>|null
 */
function failureOf(GenerationStatus $status, ?string $code, ?string $message = null): ?array
{
    $generation = Generation::factory()->create([
        'status' => $status,
        'error_code' => $code,
        'error_message' => $message,
    ]);
    $generation->loadExists('retry');

    return (new HistoryRowResource($generation))->toArray(request())['failure'];
}

test('a row in flight or succeeded has no failure, whatever its code', function (GenerationStatus $status, ?string $code) {
    expect(failureOf($status, $code, 'Something the provider wrote.'))->toBeNull();
})->with([
    GenerationStatus::Pending,
    GenerationStatus::Queued,
    GenerationStatus::Processing,
    GenerationStatus::Succeeded,
])->with([
    'no code' => null,
    'internal_error' => 'internal_error',
    'concurrency_limit_exceeded' => 'concurrency_limit_exceeded',
]);

test('a failed or rejected row shows the message of its code and the note', function (GenerationStatus $status, ?string $code, ?string $stored, string $message) {
    $failure = failureOf($status, $code, $stored);
    $canRetry = $status === GenerationStatus::Failed && $code === 'internal_error';

    expect(array_keys($failure ?? []))->toBe(['message', 'note', 'can_retry', 'retry_estimate', 'retry_affordable'])
        ->and($failure['message'] ?? null)->toBe($message)
        ->and($failure['note'] ?? null)->toBe('You were not charged.')
        ->and($failure['can_retry'] ?? null)->toBe($canRetry)
        ->and(($failure['retry_estimate'] ?? null) !== null)->toBe($canRetry);
})->with([
    'failed generation_failed' => [GenerationStatus::Failed, 'generation_failed', null, "The model couldn't make an image for this prompt. Try rewording it."],
    'failed internal_error' => [GenerationStatus::Failed, 'internal_error', null, 'Provider error. Retrying usually works.'],
    'rejected content_policy_violation' => [GenerationStatus::Rejected, 'content_policy_violation', null, "This prompt was blocked by the provider's content policy."],
    'rejected rate_limit_exceeded' => [GenerationStatus::Rejected, 'rate_limit_exceeded', null, 'The provider is busy. Try again in a minute.'],
    'rejected overloaded' => [GenerationStatus::Rejected, 'overloaded', null, 'The provider is busy. Try again in a minute.'],
    'rejected concurrency_limit_exceeded' => [GenerationStatus::Rejected, 'concurrency_limit_exceeded', null, 'The provider is busy. Try again in a minute.'],
    'rejected daily_limit_exceeded' => [GenerationStatus::Rejected, 'daily_limit_exceeded', null, 'Daily limit reached. Try again after 00:00 UTC.'],
    'rejected validation_failed' => [GenerationStatus::Rejected, 'validation_failed', 'The selected size is invalid.', 'The selected size is invalid.'],
    'rejected validation_failed, no message' => [GenerationStatus::Rejected, 'validation_failed', null, 'Something went wrong on our side.'],
    'rejected validation_failed, empty message' => [GenerationStatus::Rejected, 'validation_failed', '', 'Something went wrong on our side.'],
    'rejected invalid_api_key' => [GenerationStatus::Rejected, 'invalid_api_key', null, 'Something went wrong on our side.'],
    'rejected idempotency_key_reused' => [GenerationStatus::Rejected, 'idempotency_key_reused', null, 'Something went wrong on our side.'],
    'rejected another code' => [GenerationStatus::Rejected, 'some_future_code', null, 'Something went wrong on our side.'],
    'rejected no code' => [GenerationStatus::Rejected, null, null, 'Something went wrong on our side.'],
    'failed another code' => [GenerationStatus::Failed, 'some_future_code', null, 'Something went wrong on our side.'],
    'failed no code' => [GenerationStatus::Failed, null, null, 'Something went wrong on our side.'],
    // A code of the other terminal status is not a case of it.
    'failed validation_failed' => [GenerationStatus::Failed, 'validation_failed', 'The selected size is invalid.', 'Something went wrong on our side.'],
    'failed content_policy_violation' => [GenerationStatus::Failed, 'content_policy_violation', null, 'Something went wrong on our side.'],
]);

test('an old row that holds the provider text shows the message of its code', function (GenerationStatus $status, string $code, string $stored, string $message) {
    $failure = failureOf($status, $code, $stored);

    expect($failure['message'] ?? null)->toBe($message)
        ->and(json_encode($failure))->not->toContain($stored);
})->with([
    'failed internal_error' => [GenerationStatus::Failed, 'internal_error', 'Something went wrong on our side while generating. You were not charged; please retry.', FailureMessage::PROVIDER_ERROR],
    'failed generation_failed' => [GenerationStatus::Failed, 'generation_failed', "The model couldn't produce an image for the prompt. You were not charged.", FailureMessage::GENERATION_FAILED],
    'rejected with the old generic text' => [GenerationStatus::Rejected, 'invalid_api_key', 'Something went wrong on our side. You were not charged.', FailureMessage::GENERIC],
    'rejected validation_failed with the old generic text' => [GenerationStatus::Rejected, 'validation_failed', 'Something went wrong on our side. You were not charged.', FailureMessage::GENERIC],
    'rejected content_policy_violation' => [GenerationStatus::Rejected, 'content_policy_violation', 'Your prompt was flagged by our safety system.', FailureMessage::CONTENT_POLICY],
]);

test('the detail resource has the failure of the row', function () {
    $generation = Generation::factory()->failed()->create();
    $generation->loadExists('retry');

    expect(Arr::except((new GenerationDetailResource($generation))->toArray(request())['failure'], 'retry_estimate'))
        // The owner has bought no credits.
        ->toBe(['message' => FailureMessage::PROVIDER_ERROR, 'note' => FailureMessage::NOTE, 'can_retry' => true, 'retry_affordable' => false]);
});

test('an internal_error row can no longer retry once it has its copy', function () {
    $source = Generation::factory()->failed()->create();
    Generation::factory()->for($source->user)->create(['retry_of_id' => $source->id]);
    $source->loadExists('retry');

    expect((new HistoryRowResource($source))->toArray(request())['failure']['can_retry'] ?? null)->toBeFalse();
});

/** The estimate of a generation with these params at the current price list. */
function resourceEstimateNow(): Estimate
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        2,
    );
}

/**
 * The estimate as the resource formats it (ADR 0004).
 *
 * @return array{min: string, max: string, min_exact: string, max_exact: string}
 */
function resourceRange(Estimate $estimate): array
{
    return [
        'min' => $estimate->userMin->format(),
        'max' => $estimate->userMax->format(),
        'min_exact' => $estimate->userMin->formatFull(),
        'max_exact' => $estimate->userMax->formatFull(),
    ];
}

/**
 * The failure of a row that failed with internal_error, saved with the estimate at the prices
 * of its submit; then Pixelforge doubles the output rate and the cached prices age past the TTL.
 *
 * @return array{0: Generation, 1: Estimate}
 */
function sourceAtOldPrices(TestCase $test): array
{
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => RESOURCE_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
    ]);
    $newer = pixelforgeFixture('pricing');
    $newer['rates']['output_tokens'] = '80.00';
    Http::preventStrayRequests();
    Http::fake([RESOURCE_PIXELFORGE_BASE.'/pricing' => Http::sequence()
        ->push(pixelforgeFixture('pricing'))
        ->push($newer)]);
    $test->travelTo('2026-12-01 10:00:00');

    $old = resourceEstimateNow();
    $source = Generation::factory()->failed()->create([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png', 'https://example.com/light.png'],
        'estimate_min' => $old->userMin,
        'estimate_max' => $old->userMax,
    ]);

    $test->travel(config()->integer('services.pixelforge.pricing_ttl') + 1)->seconds();

    return [$source, $old];
}

test('the retry estimate is the estimate of the copy at the cached prices, not the stored one', function (bool $detail) {
    [$source, $old] = sourceAtOldPrices($this);
    $source->loadExists('retry');
    // Another request, e.g. the estimate of the Generate form, fetches the new prices.
    $new = resourceEstimateNow();

    $row = ($detail ? new GenerationDetailResource($source) : new HistoryRowResource($source))->toArray(Request::create('/'));

    expect($row['failure']['retry_estimate'] ?? null)->toBe([...resourceRange($new), 'source' => 'fresh'])
        ->and(Arr::except($row['failure']['retry_estimate'] ?? [], 'source'))->not->toBe($row['estimate'])
        ->and($row['estimate'])->toBe(resourceRange($old))
        ->and($new->userMax->nanos())->toBeGreaterThan($old->userMax->nanos());
    // The two fetches of the old and the new prices: the row makes none.
    Http::assertSentCount(2);
})->with([
    'History row' => false,
    'detail page' => true,
]);

test('the retry estimate of a row past the TTL uses the stale copy, says so, and fetches nothing', function (bool $detail) {
    [$source, $old] = sourceAtOldPrices($this);
    $source->loadExists('retry');

    $row = ($detail ? new GenerationDetailResource($source) : new HistoryRowResource($source))->toArray(Request::create('/'));

    expect($row['failure']['retry_estimate'] ?? null)->toBe([...resourceRange($old), 'source' => 'stale']);
    // Only the fetch of the old prices in sourceAtOldPrices.
    Http::assertSentCount(1);
})->with([
    'History row' => false,
    'detail page' => true,
]);

test('a row that cannot retry has no retry estimate and reads no price list', function (Closure $makeRow) {
    [$source] = sourceAtOldPrices($this);
    $row = $makeRow($source);
    $row->loadExists('retry');

    $failure = (new HistoryRowResource($row))->toArray(Request::create('/'))['failure'];

    expect($failure['can_retry'] ?? null)->toBeFalse()
        ->and($failure)->toHaveKey('retry_estimate', null);
    // Only the fetch of the old prices in sourceAtOldPrices.
    Http::assertSentCount(1);
})->with([
    'the copy exists' => function (Generation $source): Generation {
        Generation::factory()->for($source->user)->create(['retry_of_id' => $source->id]);

        return $source;
    },
    'failed generation_failed' => function (Generation $source): Generation {
        $source->forceFill(['error_code' => 'generation_failed'])->save();

        return $source;
    },
    'rejected internal_error' => fn (Generation $source): Generation => Generation::factory()->for($source->user)->rejected()->create(['error_code' => 'internal_error']),
]);
