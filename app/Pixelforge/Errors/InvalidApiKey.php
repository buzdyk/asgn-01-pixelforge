<?php

namespace App\Pixelforge\Errors;

use App\Pixelforge\PixelforgeRequestFailed;

/**
 * The API key is missing, malformed or revoked (invalid_api_key). A configuration error.
 */
final class InvalidApiKey extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
