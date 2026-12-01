<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use App\Pricing\CostCalculator;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('a second generation with the same pixelforge_id fails at insert', function () {
    $first = Generation::factory()->queued()->create();

    // The savepoint of DB::transaction() keeps the test transaction usable after the error.
    expect(fn () => DB::transaction(fn () => Generation::factory()->queued()->create([
        'pixelforge_id' => $first->pixelforge_id,
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect(Generation::query()->where('pixelforge_id', $first->pixelforge_id)->count())->toBe(1);
});

test('several pending generations may have no pixelforge_id', function () {
    Generation::factory()->count(3)->create();

    expect(Generation::query()->whereNull('pixelforge_id')->where('status', 'pending')->count())->toBe(3);
});

test('a user who has a generation cannot be deleted', function () {
    $generation = Generation::factory()->create();

    expect(fn () => DB::transaction(fn () => $generation->user->delete()))
        ->toThrow(QueryException::class, 'generations_user_id_foreign');

    expect(User::query()->whereKey($generation->user_id)->exists())->toBeTrue();
    expect(Generation::query()->count())->toBe(1);
});

test('the money columns read as Money, and a null one as null', function () {
    $pending = Generation::factory()->create()->fresh();
    $succeeded = Generation::factory()->succeeded()->create()->fresh();

    expect($pending->estimate_min)->toBeInstanceOf(Money::class)
        ->and($pending->estimate_min->nanos())->toBe(50_000_000)
        ->and($pending->estimate_max)->toBeInstanceOf(Money::class)
        ->and($pending->provider_cost)->toBeNull()
        ->and($pending->user_charge)->toBeNull();

    expect($succeeded->provider_cost)->toBeInstanceOf(Money::class)
        ->and($succeeded->user_charge)->toBeInstanceOf(Money::class);
});

test('the factory estimate is the user charge of a provider cost range: the cost * 5 / 4', function () {
    $generation = Generation::factory()->create()->fresh();

    expect($generation->estimate_min->nanos())->toBe(intdiv(GenerationFactory::ESTIMATED_PROVIDER_COST_MIN * 5, 4))
        ->and($generation->estimate_max->nanos())->toBe(intdiv(GenerationFactory::ESTIMATED_PROVIDER_COST_MAX * 5, 4))
        ->and($generation->estimate_min->nanos())->toBe(CostCalculator::markUp(Money::ofNanos(GenerationFactory::ESTIMATED_PROVIDER_COST_MIN))->nanos())
        ->and(GenerationFactory::ESTIMATED_PROVIDER_COST_MIN)->toBeLessThan(GenerationFactory::ESTIMATED_PROVIDER_COST_MAX);
});

test('the rates read back as the strings that Pixelforge sent', function () {
    $generation = Generation::factory()->queued()->create()->fresh();

    // jsonb keeps no key order, so compare the sorted keys and the exact strings.
    $rates = $generation->rates ?? [];
    ksort($rates);

    expect($rates)->toBe([
        'input_image_tokens' => '10.00',
        'input_text_tokens' => '5.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ]);
});

test('a guarded attribute is refused on mass assignment', function (string $attribute, mixed $value) {
    expect(fn () => new Generation([$attribute => $value]))->toThrow(MassAssignmentException::class);
})->with([
    'status' => ['status', GenerationStatus::Succeeded],
    'user_id' => ['user_id', 1],
    'estimate_min' => ['estimate_min', fn () => Money::zero()],
    'estimate_max' => ['estimate_max', fn () => Money::zero()],
    'provider_cost' => ['provider_cost', fn () => Money::zero()],
    'user_charge' => ['user_charge', fn () => Money::zero()],
    'pixelforge_id' => ['pixelforge_id', 'gen_1'],
    'rates' => ['rates', []],
    'usage' => ['usage', []],
    'image_url' => ['image_url', 'https://example.com/a.png'],
    'image_url_expires_at' => ['image_url_expires_at', '2026-12-01 00:00:00'],
    'error_code' => ['error_code', 'internal_error'],
    'error_message' => ['error_message', 'Oops'],
    'queued_at' => ['queued_at', '2026-12-01 00:00:00'],
    'started_at' => ['started_at', '2026-12-01 00:00:00'],
    'completed_at' => ['completed_at', '2026-12-01 00:00:00'],
    'rejected_at' => ['rejected_at', '2026-12-01 00:00:00'],
    'submit_outcome_unknown_at' => ['submit_outcome_unknown_at', '2026-12-01 00:00:00'],
]);

test('the request fields are fillable', function () {
    $generation = new Generation([
        'prompt' => 'A lighthouse',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png'],
    ]);

    expect($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->reference_images)->toBe(['https://example.com/style.png']);
});

test('a user has many generations and a generation has one charge', function () {
    $user = User::factory()->create();
    $generation = Generation::factory()->for($user)->succeeded()->create();

    expect($user->generations()->pluck('id')->all())->toBe([$generation->id])
        ->and($generation->charge()->exists())->toBeFalse();
});

test('each state makes a row that passes every constraint, with the fields of its status', function (string $state, array $filled, array $empty) {
    $generation = Generation::factory()->{$state}()->create()->fresh();

    expect($generation->status->value)->toBe($state);
    expect(Generation::query()->whereKey($generation->id)->where('status', $state)->exists())->toBeTrue();

    foreach ($filled as $attribute) {
        expect($generation->{$attribute})->not->toBeNull("{$attribute} is filled");
    }

    foreach ($empty as $attribute) {
        expect($generation->{$attribute})->toBeNull("{$attribute} is empty");
    }
})->with([
    'pending' => ['pending', [], [
        'pixelforge_id', 'rates', 'usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at',
        'error_code', 'error_message', 'queued_at', 'started_at', 'completed_at', 'rejected_at',
        'submit_outcome_unknown_at',
    ]],
    'queued' => ['queued', ['pixelforge_id', 'rates', 'queued_at'], [
        'usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at',
        'error_code', 'error_message', 'started_at', 'completed_at', 'rejected_at',
    ]],
    'processing' => ['processing', ['pixelforge_id', 'rates', 'queued_at', 'started_at'], [
        'usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at',
        'error_code', 'error_message', 'completed_at', 'rejected_at',
    ]],
    'succeeded' => ['succeeded', [
        'pixelforge_id', 'rates', 'usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at',
        'queued_at', 'started_at', 'completed_at',
    ], ['error_code', 'error_message', 'rejected_at']],
    'failed' => ['failed', [
        'pixelforge_id', 'rates', 'error_code', 'error_message', 'queued_at', 'started_at', 'completed_at',
    ], ['usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at', 'rejected_at']],
    'rejected' => ['rejected', ['error_code', 'error_message', 'rejected_at'], [
        'pixelforge_id', 'rates', 'usage', 'provider_cost', 'user_charge', 'image_url', 'image_url_expires_at',
        'queued_at', 'started_at', 'completed_at',
    ]],
]);

test('the succeeded state charges the provider cost plus 25%', function () {
    $generation = Generation::factory()->succeeded()->create()->fresh();

    expect($generation->user_charge?->nanos())->toBe(intdiv($generation->provider_cost?->nanos() * 5, 4));
});
