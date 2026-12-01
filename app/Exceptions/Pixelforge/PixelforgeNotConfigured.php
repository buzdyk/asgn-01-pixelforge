<?php

namespace App\Exceptions\Pixelforge;

use RuntimeException;

final class PixelforgeNotConfigured extends RuntimeException
{
    public static function missing(string $variable, string $driver): self
    {
        return new self("{$variable} is not set. The {$driver} driver of Pixelforge needs it.");
    }

    public static function unknownDriver(string $driver): self
    {
        return new self("PIXELFORGE_DRIVER \"{$driver}\" has no binding. Set PIXELFORGE_DRIVER=fake or http.");
    }

    public static function fakeInProduction(): self
    {
        return new self('The fake driver of Pixelforge never runs in production. Set PIXELFORGE_DRIVER=http.');
    }
}
