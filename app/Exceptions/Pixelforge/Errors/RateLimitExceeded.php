<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * Too many requests this minute (rate_limit_exceeded). Wait for retryAfter.
 */
final class RateLimitExceeded extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return true;
    }
}
