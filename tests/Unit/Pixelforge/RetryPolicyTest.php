<?php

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
use App\Pixelforge\RetryPolicy;
use Illuminate\Http\Client\ConnectionException;

/**
 * A policy with the default numbers and a jitter that returns its min or its max.
 */
function retryPolicy(string $jitter, int ...$values): RetryPolicy
{
    return new RetryPolicy(...$values, jitter: fn (int $min, int $max): int => $jitter === 'min' ? $min : $max);
}

/**
 * An error answer of the given type, as HttpPixelforge throws it.
 *
 * @param  class-string<PixelforgeRequestFailed>  $class
 */
function failedAnswer(string $class, int $status, ?string $code, ?int $retryAfter = null): PixelforgeRequestFailed
{
    return new $class(message: "Pixelforge POST /generations answered {$status}.", status: $status, errorCode: $code, retryAfter: $retryAfter);
}

/**
 * Each retryable exception type of ASGN-13, with no Retry-After or with the given one.
 *
 * @return array<string, Closure(?int): PixelforgeException>
 */
function retryableErrors(): array
{
    $connection = new ConnectionException('cURL error 28: Operation timed out');

    return [
        'rate_limit_exceeded' => fn (?int $r) => failedAnswer(RateLimitExceeded::class, 429, 'rate_limit_exceeded', $r),
        'concurrency_limit_exceeded' => fn (?int $r) => failedAnswer(ConcurrencyLimitExceeded::class, 429, 'concurrency_limit_exceeded', $r),
        'overloaded' => fn (?int $r) => failedAnswer(Overloaded::class, 503, 'overloaded', $r),
        'unknown 5xx' => fn (?int $r) => failedAnswer(PixelforgeRequestFailed::class, 502, null, $r),
        'unreachable' => fn (?int $r) => new PixelforgeUnreachable('GET', '/generations/gen_1', $connection),
        'outcome unknown' => fn (?int $r) => new GenerationOutcomeUnknown('0b8f6a52-7d3c-4e8e-9d6e-1c2f3a4b5c6d', $connection),
    ];
}

dataset('final errors', fn () => [
    'invalid_api_key' => [fn () => failedAnswer(InvalidApiKey::class, 401, 'invalid_api_key')],
    'validation_failed' => [fn () => failedAnswer(ValidationFailed::class, 422, 'validation_failed')],
    'content_policy_violation' => [fn () => failedAnswer(ContentPolicyViolation::class, 400, 'content_policy_violation')],
    'not_found' => [fn () => failedAnswer(NotFound::class, 404, 'not_found')],
    'idempotency_key_reused' => [fn () => failedAnswer(IdempotencyKeyReused::class, 409, 'idempotency_key_reused')],
    'daily_limit_exceeded' => [fn () => failedAnswer(DailyLimitExceeded::class, 429, 'daily_limit_exceeded', 3600)],
    'date_range_too_long' => [fn () => failedAnswer(DateRangeTooLong::class, 400, 'date_range_too_long')],
    'unknown 4xx' => [fn () => failedAnswer(PixelforgeRequestFailed::class, 418, null, 5)],
]);

dataset('retryable errors', fn () => array_map(fn (Closure $make) => [$make], retryableErrors()));

dataset('retryable errors with Retry-After', fn () => array_map(
    fn (Closure $make) => [$make],
    array_intersect_key(retryableErrors(), array_flip(['rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded', 'unknown 5xx'])),
));

it('gives up on an error that is not retryable', function (Closure $error, int $attempt, string $jitter) {
    expect(retryPolicy($jitter)->delay($error(), $attempt))->toBeNull();
})->with('final errors')->with([1, 4])->with(['min', 'max']);

it('gives up on a retryable error when the attempts run out', function (Closure $error, int $attempt, string $jitter) {
    expect(retryPolicy($jitter)->delay($error(null), $attempt))->toBeNull()
        ->and(retryPolicy($jitter)->delay($error(30), $attempt))->toBeNull();
})->with('retryable errors')->with([5, 6, 100])->with(['min', 'max']);

it('backs off with jitter when there is no Retry-After', function (Closure $error, int $attempt, string $jitter, int $expected) {
    expect(retryPolicy($jitter)->delay($error(null), $attempt))->toBe($expected);
})->with('retryable errors')->with([
    'attempt 1, min' => [1, 'min', 3],
    'attempt 1, max' => [1, 'max', 5],
    'attempt 2, min' => [2, 'min', 5],
    'attempt 2, max' => [2, 'max', 10],
    'attempt 3, min' => [3, 'min', 10],
    'attempt 3, max' => [3, 'max', 20],
    'attempt 4, min' => [4, 'min', 20],
    'attempt 4, max' => [4, 'max', 40],
]);

it('treats Retry-After as a minimum under the backoff, up to its clamp', function (Closure $error, int $retryAfter, int $attempt, string $jitter, int $expected) {
    expect(retryPolicy($jitter)->delay($error($retryAfter), $attempt))->toBe($expected);
})->with('retryable errors with Retry-After')->with([
    'a short header waits the backoff, min' => [2, 3, 'min', 10],
    'a short header waits the backoff, max' => [2, 3, 'max', 20],
    'a long header wins, min' => [30, 1, 'min', 30],
    'a long header wins, max' => [30, 4, 'max', 40],
    'a header of 0 waits the backoff' => [0, 1, 'min', 3],
    'a huge header is clamped' => [86400, 1, 'max', 600],
    'a clamped header at the last attempt' => [601, 4, 'min', 600],
]);

it('waits the backoff when it passes the clamped Retry-After', function (string $jitter, int $expected) {
    $policy = retryPolicy($jitter, 5, 5, 120, 10);

    expect($policy->delay(failedAnswer(RateLimitExceeded::class, 429, 'rate_limit_exceeded', 3600), 4))->toBe($expected);
})->with([['min', 20], ['max', 40]]);

it('grows from attempt to attempt and never passes the cap', function (?int $retryAfter, string $jitter) {
    $policy = retryPolicy($jitter, 20);
    $error = failedAnswer(Overloaded::class, 503, 'overloaded', $retryAfter);

    $delays = array_map(fn (int $attempt) => $policy->delay($error, $attempt), range(1, 19));

    $previous = 0;
    foreach ($delays as $delay) {
        expect($delay)->toBeInt()->toBeGreaterThanOrEqual($previous)->toBeLessThanOrEqual(120);
        $previous = $delay;
    }
    expect($delays[0])->toBeLessThan($delays[3])
        ->and($delays[18])->toBe($jitter === 'min' ? 60 : 120);
})->with([null, 2])->with(['min', 'max']);

it('never passes the clamped Retry-After', function () {
    $policy = retryPolicy('max', 20);
    $error = failedAnswer(RateLimitExceeded::class, 429, 'rate_limit_exceeded', 100000);

    foreach (range(1, 19) as $attempt) {
        expect($policy->delay($error, $attempt))->toBe(600);
    }
});

it('waits at most 75 s in all with no Retry-After, and 2400 s with a clamped one', function () {
    $policy = retryPolicy('max');
    $total = fn (?int $retryAfter) => array_sum(array_map(
        fn (int $attempt) => $policy->delay(failedAnswer(Overloaded::class, 503, 'overloaded', $retryAfter), $attempt),
        range(1, 4),
    ));

    expect($total(null))->toBe(75)
        ->and($total(600))->toBe(2400)
        ->and($total(86400))->toBe(2400)
        ->and($policy->delay(failedAnswer(Overloaded::class, 503, 'overloaded', 600), 5))->toBeNull();
});

it('passes the jitter half the backoff, rounded up, and the backoff', function () {
    $calls = [];
    $policy = new RetryPolicy(baseSeconds: 3, jitter: function (int $min, int $max) use (&$calls): int {
        $calls[] = [$min, $max];

        return $min;
    });
    $error = failedAnswer(Overloaded::class, 503, 'overloaded');

    foreach (range(1, 4) as $attempt) {
        $policy->delay($error, $attempt);
    }

    expect($calls)->toBe([[2, 3], [3, 6], [6, 12], [12, 24]]);
});

it('never waits 0 seconds, even with a base of 1', function () {
    expect(retryPolicy('min', 5, 1)->delay(failedAnswer(Overloaded::class, 503, 'overloaded'), 1))->toBe(1);
});

it('jitters with random_int by default, inside the bounds', function () {
    $policy = new RetryPolicy;
    $error = failedAnswer(Overloaded::class, 503, 'overloaded');

    foreach ([1 => [3, 5], 2 => [5, 10], 3 => [10, 20], 4 => [20, 40]] as $attempt => [$min, $max]) {
        expect($policy->delay($error, $attempt))->toBeGreaterThanOrEqual($min)->toBeLessThanOrEqual($max);
    }
});

it('refuses an attempt below 1', function (int $attempt) {
    expect(fn () => retryPolicy('min')->delay(failedAnswer(Overloaded::class, 503, 'overloaded'), $attempt))
        ->toThrow(InvalidArgumentException::class, "RetryPolicy attempt must be 1 or more, got {$attempt}.");
})->with([0, -1]);

it('refuses a constructor value below 1', function (string $name, int $value) {
    expect(fn () => new RetryPolicy(...[$name => $value]))
        ->toThrow(InvalidArgumentException::class, "RetryPolicy {$name} must be 1 or more, got {$value}.");
})->with(['maxAttempts', 'baseSeconds', 'capSeconds', 'maxRetryAfterSeconds'])->with([0, -5]);

it('is bound with the values of services.pixelforge.retry', function () {
    config(['services.pixelforge.retry' => [
        'max_attempts' => 2,
        'base_seconds' => 7,
        'cap_seconds' => 7,
        'max_retry_after_seconds' => 9,
    ]]);
    $policy = app(RetryPolicy::class);

    expect($policy->delay(failedAnswer(Overloaded::class, 503, 'overloaded'), 1))->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(7)
        ->and($policy->delay(failedAnswer(Overloaded::class, 503, 'overloaded', 60), 1))->toBe(9)
        ->and($policy->delay(failedAnswer(Overloaded::class, 503, 'overloaded'), 2))->toBeNull();
});
