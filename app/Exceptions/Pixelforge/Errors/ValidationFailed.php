<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * A parameter is missing or invalid (validation_failed). See param and errors.
 */
final class ValidationFailed extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
