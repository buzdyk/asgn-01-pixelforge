<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * The usage date range is longer than 92 days (date_range_too_long).
 */
final class DateRangeTooLong extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
