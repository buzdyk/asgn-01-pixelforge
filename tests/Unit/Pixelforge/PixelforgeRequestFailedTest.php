<?php

use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ValidationFailed;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

it('builds the same exception from a response and from its envelope and headers', function (int $status, string $fixture, array $headers, string $class) {
    $body = pixelforgeFixture($fixture);
    $response = new Response(new Psr7Response($status, $headers, json_encode($body, JSON_THROW_ON_ERROR)));

    $fromResponse = PixelforgeRequestFailed::fromResponse('POST', '/generations', $response);
    $fromEnvelope = PixelforgeRequestFailed::fromEnvelope('POST', '/generations', $status, $body['error'], $headers);

    expect($fromEnvelope::class)->toBe($class)
        ->and($fromResponse::class)->toBe($class)
        ->and($fromEnvelope->getMessage())->toBe($fromResponse->getMessage())
        ->and($fromEnvelope->status)->toBe($fromResponse->status)
        ->and($fromEnvelope->errorCode)->toBe($fromResponse->errorCode)
        ->and($fromEnvelope->type)->toBe($fromResponse->type)
        ->and($fromEnvelope->param)->toBe($fromResponse->param)
        ->and($fromEnvelope->errors)->toBe($fromResponse->errors)
        ->and($fromEnvelope->retryAfter)->toBe($fromResponse->retryAfter)
        ->and($fromEnvelope->retryable())->toBe($fromResponse->retryable());
})->with([
    '422 validation_failed, with param and errors' => [422, 'error-validation-failed', [], ValidationFailed::class],
    '429 concurrency_limit_exceeded, with Retry-After' => [429, 'error-concurrency-limit-exceeded', ['Retry-After' => '5'], ConcurrencyLimitExceeded::class],
]);

it('reads Retry-After whatever the case of the header name', function () {
    $exception = PixelforgeRequestFailed::fromEnvelope('POST', '/generations', 429, ['code' => 'concurrency_limit_exceeded'], ['retry-after' => '5']);

    expect($exception->retryAfter)->toBe(5);
});
