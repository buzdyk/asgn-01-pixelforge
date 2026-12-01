<?php

namespace App\Pricing;

/**
 * A range of token counts, both ends inclusive, with 0 <= min <= max.
 */
final readonly class TokenRange
{
    public function __construct(
        public int $min,
        public int $max,
    ) {}
}
