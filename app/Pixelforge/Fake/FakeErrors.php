<?php

namespace App\Pixelforge\Fake;

use App\Pixelforge\PixelforgeRequestFailed;

/**
 * The documented error answers of Pixelforge, as the PixelforgeRequestFailed that HttpPixelforge
 * builds from each of them (https://pixelforge.promptedit.dev/docs#errors).
 */
final class FakeErrors
{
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

    /** The message of PixelforgeRequestFailed::fromResponse() for the same answer. */
    private static function failed(string $method, string $path, int $status, string $code, string $type, string $message, ?int $retryAfter = null): PixelforgeRequestFailed
    {
        return new PixelforgeRequestFailed(
            message: "Pixelforge {$method} {$path} answered {$status} {$code}: {$message}",
            status: $status,
            errorCode: $code,
            type: $type,
            retryAfter: $retryAfter,
        );
    }
}
