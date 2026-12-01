<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * Pixelforge is temporarily overloaded (overloaded). Nothing was created. Wait for retryAfter.
 */
final class Overloaded extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return true;
    }
}
