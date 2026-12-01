<?php

namespace App\Exceptions\Pixelforge;

use RuntimeException;

/**
 * Each failure of a call to Pixelforge: an error answer or no answer at all.
 */
abstract class PixelforgeException extends RuntimeException
{
    /**
     * Whether the same request can succeed when it is sent again later.
     */
    abstract public function retryable(): bool;
}
