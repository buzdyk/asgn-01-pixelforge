<?php

use App\Enums\GenerationStatus;
use App\Enums\Pricing\PriceSource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\FailureMessage;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\RetryPolicy;
use App\Pricing\PricingCatalog;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Pixelforge\Fake\FakeRows;

// The paths of the app that meet a request error of the fake: the submit job, the poll and the
// price list. Each handles the typed error as it would the answer of the real API.
beforeEach(function () {
    Queue::fake();
    // The jitter takes the top of its range less 1: 4 s on the 1st attempt.
    app()->instance(RetryPolicy::class, new RetryPolicy(jitter: fn (int $min, int $max): int => $max - 1));
    $this->travelTo('2026-12-01 10:00:15');
});

function useFake(int $ratePerMinute = 60, bool $rejectKey = false): void
{
    app()->instance(Pixelforge::class, FakeRows::pixelforge(ratePerMinute: $ratePerMinute, rejectKey: $rejectKey));
}

function submitOnce(Generation $generation): SubmitGeneration
{
    $fake = new FakeJob;
    $fake->attempts = 1;
    $job = (new SubmitGeneration($generation->id))->setJob($fake);

    app()->call([$job, 'handle']);

    return $job;
}

it('rejects a row that the fake answers validation_failed, with the field error', function () {
    useFake();
    $generation = Generation::factory()->create(['prompt' => str_repeat('a', 4001)]);

    submitOnce($generation)->assertNotReleased();

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Rejected)
        ->and($row?->error_code)->toBe('validation_failed')
        ->and(FailureMessage::for(GenerationStatus::Rejected, $row?->error_code, $row?->error_message))
        ->toBe('The prompt field must not be greater than 4000 characters.');
});

it('rejects a row that the fake answers invalid_api_key, with the generic message', function () {
    useFake(rejectKey: true);
    $generation = Generation::factory()->create();

    submitOnce($generation)->assertNotReleased();

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Rejected)
        ->and($row?->error_code)->toBe('invalid_api_key')
        ->and(FailureMessage::for(GenerationStatus::Rejected, $row?->error_code, $row?->error_message))->toBe(FailureMessage::GENERIC);
});

it('retries a create that the fake answers rate_limit_exceeded after its Retry-After', function () {
    useFake(ratePerMinute: 0);
    $generation = Generation::factory()->create();

    submitOnce($generation)->assertReleased(45);

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Pending);
});

it('backs off a polled row that the fake answers invalid_api_key', function () {
    useFake(rejectKey: true);
    $row = Generation::factory()->queued()->create(['updated_at' => now()->subMinutes(5)]);

    Artisan::call('pixelforge:poll');

    expect($row->fresh()?->poll_failing_since)->not->toBeNull()
        ->and($row->fresh()?->status)->toBe(GenerationStatus::Queued);
});

it('stops the poll when the fake answers rate_limit_exceeded', function () {
    useFake(ratePerMinute: 0);
    $rows = Generation::factory()->queued()->count(2)->create(['updated_at' => now()->subMinutes(5)]);

    Artisan::call('pixelforge:poll');

    foreach ($rows as $row) {
        expect($row->fresh()?->poll_failing_since)->toBeNull()
            ->and($row->fresh()?->status)->toBe(GenerationStatus::Queued);
    }
});

it('uses the bundled price list when the fake answers invalid_api_key', function () {
    useFake(rejectKey: true);

    expect(app(PricingCatalog::class)->current()->source)->toBe(PriceSource::Fallback);
});
