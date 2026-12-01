<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pixelforge\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ContentPolicyViolation;
use App\Exceptions\Pixelforge\Errors\DailyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\DateRangeTooLong;
use App\Exceptions\Pixelforge\Errors\IdempotencyKeyReused;
use App\Exceptions\Pixelforge\Errors\InvalidApiKey;
use App\Exceptions\Pixelforge\Errors\NotFound;
use App\Exceptions\Pixelforge\Errors\Overloaded;
use App\Exceptions\Pixelforge\Errors\RateLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ValidationFailed;
use App\Exceptions\Pixelforge\GenerationOutcomeUnknown;
use App\Exceptions\Pixelforge\PixelforgeException;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Exceptions\Pixelforge\PixelforgeUnreachable;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Data\GenerationError;
use App\Pixelforge\Data\GenerationUsage;
use App\Pixelforge\Pixelforge;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const PIXELFORGE_BASE = 'https://pixelforge.test/v1';
const PIXELFORGE_KEY = 'pf_test_9c1d7e2a4b6f8a0c';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => PIXELFORGE_BASE,
        'services.pixelforge.api_key' => PIXELFORGE_KEY,
    ]);

    Http::preventStrayRequests();
});

/**
 * Collects each log line written after the call. The returned closure gives the lines so far.
 *
 * @return Closure(): list<MessageLogged>
 */
function collectLogs(): Closure
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });

    return function () use (&$logged): array {
        return $logged;
    };
}

function pixelforge(): Pixelforge
{
    return app(Pixelforge::class);
}

function sentWithKey(Request $request, string $method, string $url): bool
{
    return $request->method() === $method
        && $request->url() === $url
        && $request->header('Authorization') === ['Bearer '.PIXELFORGE_KEY]
        && $request->header('Accept') === ['application/json'];
}

it('creates a generation with only the documented keys and the idempotency key', function () {
    Http::fake([PIXELFORGE_BASE.'/generations' => Http::response(pixelforgeFixture('generation-queued'), 202)]);

    $generation = pixelforge()->createGeneration(new CreateGenerationParams(
        prompt: 'A lighthouse on a cliff at dawn, oil painting',
        size: GenerationSize::Landscape,
        quality: GenerationQuality::High,
        referenceImages: ['https://example.com/style.png'],
        metadata: ['order_id' => '1042'],
    ), '6f1c2a9e-3b7d-4e0a-9c55-2d8f1b4e7a10');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => sentWithKey($request, 'POST', PIXELFORGE_BASE.'/generations')
        && $request->header('Idempotency-Key') === ['6f1c2a9e-3b7d-4e0a-9c55-2d8f1b4e7a10']
        && $request->isJson()
        && json_decode($request->body(), true) === [
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'metadata' => ['order_id' => '1042'],
        ]);

    expect($generation->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->prompt)->toBe('A lighthouse on a cliff at dawn, oil painting')
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->quality)->toBe(GenerationQuality::High)
        ->and($generation->referenceImages)->toBe(['https://example.com/style.png'])
        ->and($generation->metadata)->toBe(['order_id' => '1042'])
        ->and($generation->imageUrl)->toBeNull()
        ->and($generation->imageUrlExpiresAt)->toBeNull()
        ->and($generation->usage)->toBeNull()
        ->and($generation->error)->toBeNull()
        ->and($generation->startedAt)->toBeNull()
        ->and($generation->completedAt)->toBeNull()
        ->and($generation->replayed)->toBeFalse()
        ->and($generation->createdAt->toIso8601ZuluString())->toBe('2026-11-04T14:03:11Z');
});

it('sends the defaults and leaves out empty reference images and metadata', function () {
    Http::fake([PIXELFORGE_BASE.'/generations' => Http::response(pixelforgeFixture('generation-queued'), 202)]);

    pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse'), 'key-1');

    Http::assertSent(fn (Request $request) => $request->data() === [
        'prompt' => 'A lighthouse',
        'size' => '1024x1024',
        'quality' => 'medium',
    ]);
});

it('sends and reads metadata with numeric keys as a JSON object', function () {
    $fixture = pixelforgeFixture('generation-queued');
    $fixture['metadata'] = (object) ['42' => 'x'];
    Http::fake([PIXELFORGE_BASE.'/generations' => Http::response($fixture, 202)]);

    $generation = pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse', metadata: ['0' => 'x']), 'key-1');

    Http::assertSent(fn (Request $request) => str_contains($request->body(), '"metadata":{"0":"x"}'));
    expect($generation->metadata)->toBe(['42' => 'x']);
});

it('marks a replayed create and returns the generation as it is now', function () {
    Http::fake([PIXELFORGE_BASE.'/generations' => Http::response(
        pixelforgeFixture('generation-succeeded'), 202, ['Idempotent-Replayed' => 'true'],
    )]);

    $generation = pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse'), 'key-1');

    Http::assertSent(fn (Request $request) => sentWithKey($request, 'POST', PIXELFORGE_BASE.'/generations')
        && $request->header('Idempotency-Key') === ['key-1']);
    expect($generation->replayed)->toBeTrue()
        ->and($generation->status)->toBe(GenerationStatus::Succeeded);
});

it('gets a succeeded generation', function () {
    Http::fake([PIXELFORGE_BASE.'/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' => Http::response(pixelforgeFixture('generation-succeeded'))]);

    $generation = pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    Http::assertSent(fn (Request $request) => sentWithKey($request, 'GET', PIXELFORGE_BASE.'/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        && ! $request->hasHeader('Idempotency-Key'));
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->imageUrl)->toBe('https://pixelforge.promptedit.dev/images/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K.png?expires=1762351409&signature=…')
        ->and($generation->usage)->toEqual(new GenerationUsage(12, 765, 6450, 3184, 10411))
        ->and($generation->error)->toBeNull()
        ->and($generation->replayed)->toBeFalse()
        ->and($generation->imageUrlExpiresAt?->toIso8601ZuluString())->toBe('2026-11-05T14:03:29Z')
        ->and($generation->startedAt?->toIso8601ZuluString())->toBe('2026-11-04T14:03:13Z')
        ->and($generation->completedAt?->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z');
});

it('gets a failed generation with its error', function () {
    Http::fake([PIXELFORGE_BASE.'/generations/*' => Http::response(pixelforgeFixture('generation-failed'))]);

    $generation = pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->usage)->toBeNull()
        ->and($generation->error)->toEqual(new GenerationError(
            'internal_error',
            'Something went wrong on our side while generating. You were not charged; please retry.',
        ));
});

it('lists generations with only the given query parameters', function (array $arguments, string $query) {
    Http::fake([PIXELFORGE_BASE.'/generations*' => Http::response(pixelforgeFixture('generation-list'))]);

    $page = pixelforge()->listGenerations(...$arguments);

    Http::assertSent(fn (Request $request) => sentWithKey($request, 'GET', PIXELFORGE_BASE.'/generations'.$query));
    expect($page->hasMore)->toBeTrue()
        ->and($page->nextCursor)->toBe('eyJjcmVhdGVkX2F0Ijoi')
        ->and($page->data)->toHaveCount(2)
        ->and($page->data[0]->status)->toBe(GenerationStatus::Succeeded)
        ->and($page->data[1]->status)->toBe(GenerationStatus::Queued);
})->with([
    'no parameters' => [[], ''],
    'limit and status' => [['limit' => 2, 'status' => GenerationStatus::Succeeded], '?limit=2&status=succeeded'],
    'cursor only' => [['cursor' => 'eyJjcmVhdGVkX2F0Ijoi'], '?cursor=eyJjcmVhdGVkX2F0Ijoi'],
    'all three' => [['limit' => 100, 'status' => GenerationStatus::Failed, 'cursor' => 'abc'], '?limit=100&status=failed&cursor=abc'],
]);

it('refuses a list limit outside 1 to 100 before any request', function (int $limit) {
    Http::fake();

    expect(fn () => pixelforge()->listGenerations($limit))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with([0, 101, -1]);

it('gets the pricing', function () {
    Http::fake([PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    $pricing = pixelforge()->getPricing();

    Http::assertSent(fn (Request $request) => sentWithKey($request, 'GET', PIXELFORGE_BASE.'/pricing'));
    expect($pricing->currency)->toBe('usd')
        ->and($pricing->unit)->toBe('per_1m_tokens')
        ->and($pricing->tokens)->toBe(pixelforgeFixture('pricing')['tokens']);
});

it('gets the usage of a UTC date range', function () {
    Http::fake([PIXELFORGE_BASE.'/usage*' => Http::response(pixelforgeFixture('usage'))]);

    // 2026-11-02 23:30 in New York is 2026-11-03 in UTC.
    $report = pixelforge()->getUsage(
        CarbonImmutable::parse('2026-11-01 00:00', 'UTC'),
        CarbonImmutable::parse('2026-11-02 23:30', 'America/New_York'),
    );

    Http::assertSent(fn (Request $request) => sentWithKey($request, 'GET', PIXELFORGE_BASE.'/usage?start_date=2026-11-01&end_date=2026-11-03'));
    $day = $report->days[0];
    expect($report->days)->toHaveCount(2)
        ->and($day->date)->toEqual(CarbonImmutable::parse('2026-11-01', 'UTC'))
        ->and($day->generations)->toBe(3)
        ->and($day->inputTextTokens)->toBe(41)
        ->and($day->inputImageTokens)->toBe(0)
        ->and($day->outputTokens)->toBe(3300)
        ->and($day->reasoningTokens)->toBe(2950)
        ->and($day->costUsd)->toBe('0.169080000')
        ->and($report->days[1]->costUsd)->toBe('0.000000000')
        ->and($report->total->date)->toBeNull()
        ->and($report->total->generations)->toBe(3)
        ->and($report->total->costUsd)->toBe('0.169080000');
});

it('keeps each rate and cost as the exact string of the fixture, never a float', function () {
    Http::fake([
        PIXELFORGE_BASE.'/generations/*' => Http::response(pixelforgeFixture('generation-succeeded')),
        PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing')),
        PIXELFORGE_BASE.'/usage*' => Http::response(pixelforgeFixture('usage')),
    ]);

    $rates = [
        pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')->rates,
        pixelforge()->getPricing()->rates,
    ];
    $report = pixelforge()->getUsage(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-02'));

    foreach ($rates as $rate) {
        expect([$rate->inputText, $rate->inputImage, $rate->output, $rate->reasoning])
            ->toBe(['5.00', '10.00', '40.00', '12.50']);
    }
    expect(array_map(fn ($day) => $day->costUsd, [...$report->days, $report->total]))
        ->toBe(['0.169080000', '0.000000000', '0.169080000']);
});

it('refuses a rate sent as a JSON number', function () {
    $fixture = pixelforgeFixture('generation-succeeded');
    $fixture['rates']['reasoning_tokens'] = 12.5;
    Http::fake([PIXELFORGE_BASE.'/generations/*' => Http::response($fixture)]);

    expect(fn () => pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K'))
        ->toThrow(UnexpectedValueException::class, 'reasoning_tokens as float');
});

it('throws PixelforgeRequestFailed with the error envelope on a non-2xx answer', function (
    int $status, string $fixture, array $headers, array $expected,
) {
    Http::fake([PIXELFORGE_BASE.'/generations' => Http::response(pixelforgeFixture($fixture), $status, $headers)]);

    try {
        pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse'), 'key-1');
        $this->fail('No exception was thrown.');
    } catch (PixelforgeRequestFailed $e) {
        expect([
            'status' => $e->status,
            'errorCode' => $e->errorCode,
            'type' => $e->type,
            'param' => $e->param,
            'errors' => $e->errors,
            'retryAfter' => $e->retryAfter,
        ])->toBe($expected)
            ->and($e->getMessage())->toContain("POST /generations answered {$status} {$expected['errorCode']}")
            ->and($e->errorMessage)->toBe(pixelforgeFixture($fixture)['error']['message']);
    }

    Http::assertSentCount(1);
})->with([
    'validation failed' => [422, 'error-validation-failed', [], [
        'status' => 422,
        'errorCode' => 'validation_failed',
        'type' => 'invalid_request_error',
        'param' => 'size',
        'errors' => ['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']],
        'retryAfter' => null,
    ]],
    'rate limited' => [429, 'error-rate-limit-exceeded', ['Retry-After' => '30'], [
        'status' => 429,
        'errorCode' => 'rate_limit_exceeded',
        'type' => 'rate_limit_error',
        'param' => null,
        'errors' => [],
        'retryAfter' => 30,
    ]],
    'invalid key' => [401, 'error-invalid-api-key', [], [
        'status' => 401,
        'errorCode' => 'invalid_api_key',
        'type' => 'authentication_error',
        'param' => null,
        'errors' => [],
        'retryAfter' => null,
    ]],
]);

it('throws PixelforgeRequestFailed on a non-2xx answer with no error envelope', function () {
    Http::fake([PIXELFORGE_BASE.'/pricing' => Http::response('Bad Gateway', 502)]);

    expect(fn () => pixelforge()->getPricing())->toThrow(function (PixelforgeRequestFailed $e) {
        expect($e->status)->toBe(502)
            ->and($e->errorCode)->toBeNull()
            ->and($e->type)->toBeNull()
            ->and($e->errorMessage)->toBeNull()
            ->and($e->errors)->toBe([]);
    });
});

$create = fn () => pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse'), 'key-1');
$get = fn () => pixelforge()->getGeneration('gen_1');
$usage = fn () => pixelforge()->getUsage(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-01'));

it('throws one typed exception per error code, chosen by the code', function (
    ?int $status, string|array|null $body, array $headers, Closure $call, array $expected,
) {
    // 22:30 in New York is 03:30 UTC of the next day, so the next UTC midnight is 2026-11-06.
    $this->travelTo(CarbonImmutable::parse('2026-11-04T22:30:00-05:00'));
    Http::fake([PIXELFORGE_BASE.'/*' => $status === null
        ? Http::failedConnection('cURL error 28: Operation timed out')
        : Http::response($body, $status, $headers)]);

    try {
        $call();
        $this->fail('No exception was thrown.');
    } catch (PixelforgeException $e) {
        $actual = [
            'class' => $e::class,
            'retryable' => $e->retryable(),
            'retryAfter' => $e instanceof PixelforgeRequestFailed ? $e->retryAfter : null,
        ];
        if ($e instanceof ValidationFailed) {
            $actual += ['param' => $e->param, 'errors' => $e->errors];
        }
        if ($e instanceof DailyLimitExceeded) {
            $actual += ['resetsAt' => $e->resetsAt->format('Y-m-d\TH:i:sP')];
        }
        if ($e instanceof PixelforgeUnreachable) {
            $actual += ['previous' => $e->getPrevious() instanceof ConnectionException];
        }
        if ($e instanceof GenerationOutcomeUnknown) {
            $actual += ['idempotencyKey' => $e->idempotencyKey];
        }

        expect($actual)->toBe($expected);
    }
})->with([
    '401 invalid_api_key' => [401, pixelforgeFixture('error-invalid-api-key'), [], $get, [
        'class' => InvalidApiKey::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    '422 validation_failed' => [422, pixelforgeFixture('error-validation-failed'), [], $create, [
        'class' => ValidationFailed::class, 'retryable' => false, 'retryAfter' => null,
        'param' => 'size',
        'errors' => ['size' => ['The size must be one of: 1024x1024, 1536x1024, 1024x1536.']],
    ]],
    '400 content_policy_violation' => [400, pixelforgeFixture('error-content-policy-violation'), [], $create, [
        'class' => ContentPolicyViolation::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    '404 not_found' => [404, pixelforgeFixture('error-not-found'), [], $get, [
        'class' => NotFound::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    '409 idempotency_key_reused' => [409, pixelforgeFixture('error-idempotency-key-reused'), [], $create, [
        'class' => IdempotencyKeyReused::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    '429 rate_limit_exceeded' => [429, pixelforgeFixture('error-rate-limit-exceeded'), ['Retry-After' => '30'], $create, [
        'class' => RateLimitExceeded::class, 'retryable' => true, 'retryAfter' => 30,
    ]],
    '429 rate_limit_exceeded, Retry-After not whole seconds' => [429, pixelforgeFixture('error-rate-limit-exceeded'), ['Retry-After' => '1.5'], $get, [
        'class' => RateLimitExceeded::class, 'retryable' => true, 'retryAfter' => null,
    ]],
    '429 concurrency_limit_exceeded' => [429, pixelforgeFixture('error-concurrency-limit-exceeded'), ['Retry-After' => '5'], $create, [
        'class' => ConcurrencyLimitExceeded::class, 'retryable' => true, 'retryAfter' => 5,
    ]],
    '429 concurrency_limit_exceeded, no Retry-After' => [429, pixelforgeFixture('error-concurrency-limit-exceeded'), [], $create, [
        'class' => ConcurrencyLimitExceeded::class, 'retryable' => true, 'retryAfter' => null,
    ]],
    '429 daily_limit_exceeded' => [429, pixelforgeFixture('error-daily-limit-exceeded'), [], $create, [
        'class' => DailyLimitExceeded::class, 'retryable' => false, 'retryAfter' => null,
        'resetsAt' => '2026-11-06T00:00:00+00:00',
    ]],
    '503 overloaded' => [503, pixelforgeFixture('error-overloaded'), ['Retry-After' => '2'], $create, [
        'class' => Overloaded::class, 'retryable' => true, 'retryAfter' => 2,
    ]],
    '422 date_range_too_long' => [422, pixelforgeFixture('error-date-range-too-long'), [], $usage, [
        'class' => DateRangeTooLong::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    'a known code under another status' => [503, pixelforgeFixture('error-not-found'), [], $get, [
        'class' => NotFound::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    'unknown code, 4xx' => [400, pixelforgeFixture('error-unknown-code'), [], $create, [
        'class' => PixelforgeRequestFailed::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    'unknown code, 5xx' => [500, pixelforgeFixture('error-unknown-code'), ['Retry-After' => '7'], $create, [
        'class' => PixelforgeRequestFailed::class, 'retryable' => true, 'retryAfter' => 7,
    ]],
    'no error envelope, 5xx' => [502, 'Bad Gateway', [], $get, [
        'class' => PixelforgeRequestFailed::class, 'retryable' => true, 'retryAfter' => null,
    ]],
    'no error envelope, 4xx' => [403, 'Forbidden', [], $get, [
        'class' => PixelforgeRequestFailed::class, 'retryable' => false, 'retryAfter' => null,
    ]],
    'connection error or timeout on a GET' => [null, null, [], $get, [
        'class' => PixelforgeUnreachable::class, 'retryable' => true, 'retryAfter' => null,
        'previous' => true,
    ]],
    'connection error or timeout on create' => [null, null, [], $create, [
        'class' => GenerationOutcomeUnknown::class, 'retryable' => true, 'retryAfter' => null,
        'previous' => true, 'idempotencyKey' => 'key-1',
    ]],
]);

it('logs an invalid API key at error level, without the key', function () {
    Http::fake([PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('error-invalid-api-key'), 401)]);

    $logged = collectLogs();

    expect(fn () => pixelforge()->getPricing())->toThrow(InvalidApiKey::class);

    $lines = $logged();
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe('error')
        ->and($lines[0]->context)->toBe(['method' => 'GET', 'path' => '/pricing', 'status' => 401])
        ->and(json_encode([$lines[0]->message, $lines[0]->context]))->not->toContain(PIXELFORGE_KEY);
});

it('refuses an unknown status, size or quality', function (string $field, string $value) {
    $fixture = pixelforgeFixture('generation-succeeded');
    $fixture[$field] = $value;
    Http::fake([PIXELFORGE_BASE.'/generations/*' => Http::response($fixture)]);

    expect(fn () => pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K'))
        ->toThrow(UnexpectedValueException::class, "unknown {$field} \"{$value}\"");
})->with([
    ['status', 'cancelled'],
    ['size', '512x512'],
    ['quality', 'ultra'],
]);

it('refuses a time or a date that is not a real ISO-8601 value', function (string $fixture, string $path, string $value, Closure $call) {
    $body = pixelforgeFixture($fixture);
    data_set($body, $path, $value);
    Http::fake([PIXELFORGE_BASE.'/*' => Http::response($body)]);

    expect($call)->toThrow(UnexpectedValueException::class, Str::afterLast($path, '.').' as string');
})->with([
    'empty created_at' => ['generation-succeeded', 'created_at', '', fn () => pixelforge()->getGeneration('gen_1')],
    'created_at not a time' => ['generation-succeeded', 'created_at', 'nope', fn () => pixelforge()->getGeneration('gen_1')],
    'usage date that rolls over' => ['usage', 'data.0.date', '2026-02-31', fn () => pixelforge()->getUsage(now()->toImmutable(), now()->toImmutable())],
]);

it('reads a time with fractional seconds or an offset as UTC', function (string $value, string $expected) {
    $fixture = pixelforgeFixture('generation-succeeded');
    $fixture['created_at'] = $value;
    Http::fake([PIXELFORGE_BASE.'/generations/*' => Http::response($fixture)]);

    expect(pixelforge()->getGeneration('gen_1')->createdAt->format('Y-m-d\TH:i:s.uP'))->toBe($expected);
})->with([
    'Z' => ['2026-11-04T14:03:11Z', '2026-11-04T14:03:11.000000+00:00'],
    'fractional seconds' => ['2026-11-04T14:03:11.123456Z', '2026-11-04T14:03:11.123456+00:00'],
    'offset' => ['2026-11-04T16:03:11+02:00', '2026-11-04T14:03:11.000000+00:00'],
]);

it('logs the rate limit headers once per response, without the key', function () {
    Http::fake([PIXELFORGE_BASE.'/generations/*' => Http::response(
        pixelforgeFixture('generation-succeeded'), 200, ['X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '57'],
    )]);

    $logged = collectLogs();

    pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    $lines = $logged();
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe('debug')
        ->and($lines[0]->message)->toBe('Pixelforge rate limit')
        ->and($lines[0]->context)->toBe([
            'method' => 'GET',
            'path' => '/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
            'limit' => '60',
            'remaining' => '57',
        ]);
});

it('logs nothing for a response with no rate limit headers', function () {
    Http::fake([PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    $logged = collectLogs();

    pixelforge()->getPricing();

    expect($logged())->toBe([]);
});

it('puts the API key in no log line and no exception message', function () {
    $headers = ['X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '0', 'Retry-After' => '12'];
    Http::fake([
        PIXELFORGE_BASE.'/generations' => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429, $headers),
        PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('error-invalid-api-key'), 401, $headers),
        PIXELFORGE_BASE.'/usage*' => Http::failedConnection(),
    ]);

    $logged = collectLogs();
    $messages = [];
    foreach ([
        fn () => pixelforge()->createGeneration(new CreateGenerationParams('A lighthouse'), 'key-1'),
        fn () => pixelforge()->getPricing(),
        fn () => pixelforge()->getUsage(now()->toImmutable(), now()->toImmutable()),
    ] as $call) {
        try {
            $call();
        } catch (Throwable $e) {
            $messages[] = $e->getMessage();
        }
    }

    expect($messages)->toHaveCount(3)
        ->and($logged())->toHaveCount(3)
        ->and(json_encode([$messages, array_map(fn (MessageLogged $log) => [$log->message, $log->context], $logged())]))
        ->not->toContain(PIXELFORGE_KEY);
});
