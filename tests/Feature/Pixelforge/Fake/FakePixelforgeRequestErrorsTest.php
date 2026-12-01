<?php

use App\Enums\Pixelforge\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\DailyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\IdempotencyKeyReused;
use App\Exceptions\Pixelforge\Errors\InvalidApiKey;
use App\Exceptions\Pixelforge\Errors\RateLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ValidationFailed;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Models\FakeGeneration;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Fake\FakePixelforge;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Pixelforge\Fake\FakeRows;

// The lifecycle jobs of a create have their own tests (FakeLifecycleTest).
beforeEach(function () {
    Queue::fake();
    $this->travelTo('2026-12-01 10:00:15');
});

/**
 * The exception that $call throws, or a failed test when it throws none.
 *
 * @param  Closure(): mixed  $call
 */
function fakeError(Closure $call): PixelforgeRequestFailed
{
    try {
        $call();
    } catch (PixelforgeRequestFailed $e) {
        return $e;
    }

    throw new LogicException('The fake answered with no error.');
}

/**
 * Each call of the interface, on the given fake.
 *
 * @return array<string, Closure(FakePixelforge): mixed>
 */
function everyFakeCall(): array
{
    return [
        'create' => fn (FakePixelforge $fake) => $fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1'),
        'get' => fn (FakePixelforge $fake) => $fake->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K'),
        'list' => fn (FakePixelforge $fake) => $fake->listGenerations(),
        'usage' => fn (FakePixelforge $fake) => $fake->getUsage(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')),
        'pricing' => fn (FakePixelforge $fake) => $fake->getPricing(),
    ];
}

it('answers invalid create params with 422 validation_failed and stores nothing', function (CreateGenerationParams $params, string $param) {
    $e = fakeError(fn () => FakeRows::pixelforge()->createGeneration($params, 'key-1'));

    expect($e)->toBeInstanceOf(ValidationFailed::class)
        ->and($e->retryable())->toBeFalse()
        ->and($e->status)->toBe(422)
        ->and($e->errorCode)->toBe('validation_failed')
        ->and($e->type)->toBe('invalid_request_error')
        ->and($e->param)->toBe($param)
        ->and($e->errors)->toHaveKey($param)
        ->and($e->errors[$param])->toHaveCount(1)
        ->and($e->errors[$param][0])->toBeString()->toEndWith('.')
        ->and($e->errorMessage)->toBe($e->errors[$param][0])
        ->and($e->retryAfter)->toBeNull()
        ->and(FakeGeneration::query()->count())->toBe(0);
})->with([
    'an empty prompt' => [new CreateGenerationParams(''), 'prompt'],
    'a prompt of spaces' => [new CreateGenerationParams('   '), 'prompt'],
    'a prompt of 4,001 characters' => [new CreateGenerationParams(str_repeat('é', 4001)), 'prompt'],
    '5 reference images' => [new CreateGenerationParams('A cat', referenceImages: array_fill(0, 5, 'https://example.com/a.png')), 'reference_images'],
    'a reference image that is not a URL' => [new CreateGenerationParams('A cat', referenceImages: ['not a url']), 'reference_images'],
    'an ftp reference image' => [new CreateGenerationParams('A cat', referenceImages: ['ftp://example.com/a.png']), 'reference_images'],
    'metadata of 21 keys' => [new CreateGenerationParams('A cat', metadata: array_fill_keys(range('a', 'u'), 'x')), 'metadata'],
    'a metadata value of 501 characters' => [new CreateGenerationParams('A cat', metadata: ['note' => str_repeat('é', 501)]), 'metadata'],
]);

it('takes the params at each limit', function () {
    $params = new CreateGenerationParams(
        prompt: str_repeat('é', 4000),
        referenceImages: ['https://example.com/1.png', 'http://example.com/2.png', 'https://example.com/3.png', 'https://example.com/4.png'],
        metadata: array_fill_keys(range('a', 't'), str_repeat('é', 500)),
    );

    FakeRows::pixelforge()->createGeneration($params, 'key-1');

    expect(FakeGeneration::query()->count())->toBe(1);
});

it('names the first invalid param and lists every problem', function () {
    $params = new CreateGenerationParams('', referenceImages: ['not a url'], metadata: ['note' => str_repeat('x', 501)]);

    $e = fakeError(fn () => FakeRows::pixelforge()->createGeneration($params, 'key-1'));

    expect($e->param)->toBe('prompt')
        ->and(array_keys($e->errors))->toBe(['prompt', 'reference_images', 'metadata']);
});

it('answers a reused key with invalid params with the 422, not the 409', function () {
    $fake = FakeRows::pixelforge();
    $fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1');

    expect(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams(''), 'key-1')))->toBeInstanceOf(ValidationFailed::class)
        ->and(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams('A dog'), 'key-1')))->toBeInstanceOf(IdempotencyKeyReused::class);
});

it('counts each call but the pricing toward the rate limit, failed calls and replays too', function () {
    $fake = FakeRows::pixelforge(ratePerMinute: 5);

    $fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1');
    $fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1');
    fakeError(fn () => $fake->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K'));
    fakeError(fn () => $fake->createGeneration(new CreateGenerationParams(''), 'key-2'));
    $fake->getPricing();
    $fake->getPricing();
    $fake->listGenerations();

    foreach (everyFakeCall() as $name => $call) {
        if ($name === 'pricing') {
            $call($fake);

            continue;
        }

        $e = fakeError(fn () => $call($fake));

        expect($e)->toBeInstanceOf(RateLimitExceeded::class)
            ->and($e->retryable())->toBeTrue()
            ->and($e->status)->toBe(429)
            ->and($e->errorCode)->toBe('rate_limit_exceeded')
            ->and($e->type)->toBe('rate_limit_error')
            ->and($e->retryAfter)->toBe(45);
    }

    expect(FakeGeneration::query()->count())->toBe(1);
});

it('checks the rate limit before the params of a create', function () {
    $fake = FakeRows::pixelforge(ratePerMinute: 1);
    $fake->listGenerations();

    expect(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams(''), 'key-1')))->toBeInstanceOf(RateLimitExceeded::class);
});

it('counts in fixed UTC minute windows, with Retry-After to the end of the window', function (string $at, int $retryAfter) {
    $this->travelTo($at);
    $fake = FakeRows::pixelforge(ratePerMinute: 1);
    $fake->listGenerations();

    expect(fakeError(fn () => $fake->listGenerations())->retryAfter)->toBe($retryAfter);

    $this->travelTo(CarbonImmutable::parse($at)->startOfMinute()->addMinute());

    expect($fake->listGenerations()->data)->toBe([]);
})->with([
    'the first second' => ['2026-12-01 10:00:00', 60],
    'the last second' => ['2026-12-01 10:00:59', 1],
    'the middle' => ['2026-12-01 10:00:30', 30],
]);

it('keeps one counter for the app, not one per instance', function () {
    FakeRows::pixelforge(ratePerMinute: 2)->listGenerations();
    FakeRows::pixelforge(ratePerMinute: 2)->listGenerations();

    expect(fakeError(fn () => FakeRows::pixelforge(ratePerMinute: 2)->listGenerations()))->toBeInstanceOf(RateLimitExceeded::class);
});

it('shares the minute counter between processes through the database cache store', function () {
    // Each process builds its own repository on the database store: they share only the rows of
    // the cache table, as the web process, the queue worker and the scheduler do.
    $process = fn (): Repository => Cache::build(config()->array('cache.stores.database'));
    $web = FakeRows::pixelforge(ratePerMinute: 2, cache: $process());
    $worker = FakeRows::pixelforge(ratePerMinute: 2, cache: $process());

    $web->listGenerations();
    $worker->listGenerations();

    expect(fakeError(fn () => $web->listGenerations()))->toBeInstanceOf(RateLimitExceeded::class)
        ->and(fakeError(fn () => $worker->listGenerations()))->toBeInstanceOf(RateLimitExceeded::class)
        ->and(DB::table(config()->string('cache.stores.database.table'))->where('key', 'like', '%fake-pixelforge:requests:2026-12-01T10:00')->value('value'))->toContain('4');
});

it('answers a create past the daily limit with 429 daily_limit_exceeded and no Retry-After', function () {
    FakeRows::store(['status' => GenerationStatus::Succeeded, 'created_at' => CarbonImmutable::parse('2026-12-01 00:00:00')]);
    FakeRows::store(['status' => GenerationStatus::Failed, 'created_at' => CarbonImmutable::parse('2026-12-01 09:00:00')]);

    $e = fakeError(fn () => FakeRows::pixelforge(dailyLimit: 2)->createGeneration(new CreateGenerationParams('A cat'), 'key-1'));

    expect($e)->toBeInstanceOf(DailyLimitExceeded::class)
        ->and($e->retryable())->toBeFalse()
        ->and($e->status)->toBe(429)
        ->and($e->errorCode)->toBe('daily_limit_exceeded')
        ->and($e->type)->toBe('rate_limit_error')
        ->and($e->retryAfter)->toBeNull()
        ->and(FakeGeneration::query()->count())->toBe(2);
});

it('counts the generations created in the UTC day, not replays or rejected creates', function () {
    FakeRows::store(['status' => GenerationStatus::Succeeded, 'created_at' => CarbonImmutable::parse('2026-11-30 23:59:59')]);
    $fake = FakeRows::pixelforge(dailyLimit: 2);
    $first = $fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1');

    expect($fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1')->id)->toBe($first->id)
        ->and(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams('A cat [blocked]'), 'key-2'))->errorCode)->toBe('content_policy_violation')
        ->and(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams(''), 'key-3'))->errorCode)->toBe('validation_failed');

    $fake->createGeneration(new CreateGenerationParams('A dog'), 'key-4');

    expect(fakeError(fn () => $fake->createGeneration(new CreateGenerationParams('A bird'), 'key-5')))->toBeInstanceOf(DailyLimitExceeded::class)
        // A replay of a key of the day still answers once the quota is used up.
        ->and($fake->createGeneration(new CreateGenerationParams('A cat'), 'key-1')->replayed)->toBeTrue();

    $this->travelTo('2026-12-02 00:00:00');

    expect($fake->createGeneration(new CreateGenerationParams('A bird'), 'key-5')->replayed)->toBeFalse();
});

it('answers the daily limit, not the concurrency limit, when both are full', function () {
    FakeRows::store(['status' => GenerationStatus::Queued]);
    FakeRows::store(['status' => GenerationStatus::Processing]);
    FakeRows::store(['status' => GenerationStatus::Processing]);

    expect(fakeError(fn () => FakeRows::pixelforge(dailyLimit: 3)->createGeneration(new CreateGenerationParams('A cat'), 'key-1')))->toBeInstanceOf(DailyLimitExceeded::class)
        ->and(fakeError(fn () => FakeRows::pixelforge(dailyLimit: 4)->createGeneration(new CreateGenerationParams('A cat'), 'key-1')))->toBeInstanceOf(ConcurrencyLimitExceeded::class);
});

it('answers each call 401 invalid_api_key before any other check when reject_key is on', function (string $name) {
    $log = Log::spy();
    // Each other check would fail too: no call is left this minute, and the prompt is empty.
    $fake = FakeRows::pixelforge(ratePerMinute: 0, dailyLimit: 0, rejectKey: true);
    $call = $name === 'create'
        ? fn () => $fake->createGeneration(new CreateGenerationParams(''), 'key-1')
        : fn () => everyFakeCall()[$name]($fake);

    $e = fakeError($call);

    expect($e)->toBeInstanceOf(InvalidApiKey::class)
        ->and($e->retryable())->toBeFalse()
        ->and($e->status)->toBe(401)
        ->and($e->errorCode)->toBe('invalid_api_key')
        ->and($e->type)->toBe('authentication_error')
        ->and(FakeGeneration::query()->count())->toBe(0);
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $message === 'Pixelforge rejected the API key. Check PIXELFORGE_API_KEY.'
        && array_keys($context) === ['method', 'path', 'status']
        && $context['status'] === 401);
})->with(array_keys(everyFakeCall()));

it('answers the pricing with no rate limit left', function () {
    expect(FakeRows::pixelforge(ratePerMinute: 0)->getPricing()->rates->output)->toBe('40.00');
});
