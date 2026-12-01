<?php

namespace App\Pixelforge\Errors;

use App\Pixelforge\PixelforgeRequestFailed;

/**
 * The idempotency key was already used with other parameters (idempotency_key_reused). A bug on our side.
 */
final class IdempotencyKeyReused extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
