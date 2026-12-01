<?php

namespace App\Pixelforge\Errors;

use App\Pixelforge\PixelforgeRequestFailed;

/**
 * No such resource, or it belongs to another account (not_found).
 */
final class NotFound extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
