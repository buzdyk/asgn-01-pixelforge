<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;

/**
 * One line of the cost breakdown that a user sees: the tokens of one type times the user rate.
 * Never a provider figure (ADR 0005).
 */
final readonly class BreakdownLine
{
    /**
     * @param  int  $tokens  a count, not money
     * @param  Money  $ratePerMillion  the user rate per 1M tokens
     * @param  Money  $amount  tokens × the user rate per token, exact
     */
    public function __construct(
        public TokenType $type,
        public int $tokens,
        public Money $ratePerMillion,
        public Money $amount,
    ) {}
}
