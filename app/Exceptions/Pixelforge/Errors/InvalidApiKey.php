<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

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
