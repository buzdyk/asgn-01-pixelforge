<?php

namespace App\Pixelforge;

use RuntimeException;

final class PixelforgeNotConfigured extends RuntimeException
{
    public static function missing(string $variable): self
    {
        return new self("{$variable} is not set. The http driver of Pixelforge needs it.");
    }

    public static function unknownDriver(string $driver): self
    {
        return new self("PIXELFORGE_DRIVER \"{$driver}\" has no binding. Set PIXELFORGE_DRIVER=http.");
    }
}
