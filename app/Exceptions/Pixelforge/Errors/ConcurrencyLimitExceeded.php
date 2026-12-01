<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * Too many generations queued or processing (concurrency_limit_exceeded). Wait for retryAfter.
 */
final class ConcurrencyLimitExceeded extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return true;
    }
}
