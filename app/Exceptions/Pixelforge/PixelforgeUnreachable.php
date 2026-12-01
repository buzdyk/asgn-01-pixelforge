<?php

namespace App\Exceptions\Pixelforge;

use Illuminate\Http\Client\ConnectionException;

/**
 * No answer from Pixelforge: a connection error or a timeout.
 */
class PixelforgeUnreachable extends PixelforgeException
{
    public function __construct(string $method, string $path, ConnectionException $previous)
    {
        parent::__construct("Pixelforge {$method} {$path} got no answer: {$previous->getMessage()}", 0, $previous);
    }

    public function retryable(): bool
    {
        return true;
    }
}
