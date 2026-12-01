<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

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
