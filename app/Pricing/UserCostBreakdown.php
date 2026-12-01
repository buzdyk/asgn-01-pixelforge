<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;

/**
 * Turns the usage and the rates of a finished generation into the lines that the user sees:
 * the tokens of each type times the user rate, which is the provider rate * 5 / 4 per token.
 * Each per-token rate is a multiple of 4 nanodollars (Rates), so no line rounds, and the lines
 * sum to the user charge exactly (ADR 0002, ADR 0005).
 */
final class UserCostBreakdown
{
    /** The rates are in USD per 1M tokens. */
    private const TOKENS_PER_RATE = 1_000_000;

    /**
     * @return list<BreakdownLine> one per TokenType, in the order of the cases
     */
    public function lines(Usage $usage, Rates $rates): array
    {
        $lines = [];

        foreach (TokenType::cases() as $type) {
            $userRate = CostCalculator::markUp(Money::ofNanos($rates->perTokenNanos($type)))->nanos();
            $tokens = $usage->tokens($type);

            $lines[] = new BreakdownLine(
                type: $type,
                tokens: $tokens,
                ratePerMillion: Money::ofNanos(CostCalculator::multiply($userRate, self::TOKENS_PER_RATE)),
                amount: Money::ofNanos(CostCalculator::multiply($tokens, $userRate)),
            );
        }

        return $lines;
    }
}
