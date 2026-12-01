<?php

namespace App\Pricing;

use App\Enums\Pricing\PriceSource;
use App\Enums\Pricing\TokenType;
use App\Money\Money;

/**
 * The min/max cost of a generation before it is submitted. Part of the usage is known only
 * after the generation finishes, so each amount is a range. It is never a charge.
 */
final readonly class Estimate
{
    /**
     * @param  Money  $userMin  what goes into generations.estimate_min
     * @param  Money  $userMax  what goes into generations.estimate_max, and the hold
     * @param  array<string, TokenRange>  $tokens  keyed by TokenType value
     * @param  PriceSource  $source  of the price list, so the screen can say "stale" or "fallback"
     * @param  array<string, Money>  $userMinParts  the user amount of each token type at the min, keyed by
     *                                              TokenType value in TokenType order; they add up to $userMin
     * @param  array<string, Money>  $userMaxParts  the same at the max; they add up to $userMax
     */
    public function __construct(
        public Money $providerMin,
        public Money $providerMax,
        public Money $userMin,
        public Money $userMax,
        public array $tokens,
        public PriceSource $source,
        public array $userMinParts,
        public array $userMaxParts,
    ) {}
}
