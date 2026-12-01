<?php

namespace App\Pixelforge\Errors;

use App\Pixelforge\PixelforgeRequestFailed;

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
