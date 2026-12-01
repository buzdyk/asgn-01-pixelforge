<?php

namespace App\Pixelforge\Fake;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * The documented error answers of Pixelforge (https://pixelforge.promptedit.dev/docs#errors). Each
 * goes through PixelforgeRequestFailed::fromEnvelope(), as the answers of HttpPixelforge do, so the
 * code picks the same typed exception.
 */
final class FakeErrors
{
    public static function invalidApiKey(string $method, string $path): PixelforgeRequestFailed
    {
        return self::failed($method, $path, 401, 'invalid_api_key', 'authentication_error', 'The API key is missing, malformed or revoked.');
    }

    /**
     * @param  non-empty-array<string, list<string>>  $errors  Every problem, by parameter; the first names param.
     */
    public static function validationFailed(string $method, string $path, array $errors): PixelforgeRequestFailed
    {
        $param = array_key_first($errors);

        return self::failed($method, $path, 422, 'validation_failed', 'invalid_request_error', $errors[$param][0] ?? 'A parameter is invalid.', param: $param, errors: $errors);
    }

    /** @param  int  $retryAfter  Whole seconds to the end of the minute window. */
    public static function rateLimitExceeded(string $method, string $path, int $retryAfter): PixelforgeRequestFailed
    {
        return self::failed($method, $path, 429, 'rate_limit_exceeded', 'rate_limit_error', 'Too many requests this minute.', retryAfter: $retryAfter);
    }

    public static function dailyLimitExceeded(): PixelforgeRequestFailed
    {
        return self::failed('POST', '/generations', 429, 'daily_limit_exceeded', 'rate_limit_error', 'The daily generation quota (UTC) is used up.');
    }

    public static function dateRangeTooLong(): PixelforgeRequestFailed
    {
        return self::failed('GET', '/usage', 422, 'date_range_too_long', 'invalid_request_error', 'The usage date range covers too many days.');
    }

    public static function contentPolicyViolation(): PixelforgeRequestFailed
    {
        return self::failed('POST', '/generations', 400, 'content_policy_violation', 'invalid_request_error', 'The prompt was rejected. Nothing was created or billed.');
    }

    public static function overloaded(): PixelforgeRequestFailed
    {
        return self::failed('POST', '/generations', 503, 'overloaded', 'api_error', 'Pixelforge is temporarily overloaded. Nothing was created; retry.', retryAfter: 2);
    }

    public static function concurrencyLimitExceeded(): PixelforgeRequestFailed
    {
        return self::failed('POST', '/generations', 429, 'concurrency_limit_exceeded', 'rate_limit_error', 'Too many generations queued or processing.', retryAfter: 5);
    }

    public static function idempotencyKeyReused(): PixelforgeRequestFailed
    {
        return self::failed('POST', '/generations', 409, 'idempotency_key_reused', 'idempotency_error', 'The Idempotency-Key was already used with different parameters.');
    }

    public static function notFound(string $id): PixelforgeRequestFailed
    {
        return self::failed('GET', '/generations/'.rawurlencode($id), 404, 'not_found', 'invalid_request_error', 'No such generation.');
    }

    /**
     * The exception of PixelforgeRequestFailed::fromResponse() for the same answer.
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function failed(string $method, string $path, int $status, string $code, string $type, string $message, ?int $retryAfter = null, ?string $param = null, array $errors = []): PixelforgeRequestFailed
    {
        $error = ['type' => $type, 'code' => $code, 'message' => $message];

        if ($param !== null) {
            $error += ['param' => $param, 'errors' => $errors];
        }

        return PixelforgeRequestFailed::fromEnvelope(
            $method,
            $path,
            $status,
            $error,
            $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
        );
    }
}
