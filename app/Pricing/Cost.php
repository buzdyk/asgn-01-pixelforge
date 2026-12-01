<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;

/**
 * What Pixelforge charged us for a generation and what we charge the user.
 */
final readonly class Cost
{
    /**
     * @param  array<string, Money>  $lines  provider cost per token type, keyed by TokenType value
     */
    public function __construct(
        public Money $providerCost,
        public Money $userCharge,
        public array $lines,
    ) {}
}
