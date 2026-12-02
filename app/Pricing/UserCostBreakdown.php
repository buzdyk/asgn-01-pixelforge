<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;

/**
 * Turns the usage and the rates of a finished generation into the lines that the user sees:
 * the tokens of each type, the user rate per 1M tokens (the provider rate * 5 / 4), and the
 * marked-up provider line. Each line is marked up as CostCalculator does, so the lines sum to
 * the user charge exactly (ADR 0002, ADR 0005).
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
            $rate = $rates->perTokenNanos($type);
            $tokens = $usage->tokens($type);

            $lines[] = new BreakdownLine(
                type: $type,
                tokens: $tokens,
                // A rate per 1M tokens is a multiple of 4 nanodollars, so this markup never rounds.
                ratePerMillion: CostCalculator::markUp(Money::ofNanos(CostCalculator::multiply($rate, self::TOKENS_PER_RATE))),
                amount: CostCalculator::markUp(Money::ofNanos(CostCalculator::multiply($tokens, $rate))),
            );
        }

        return $lines;
    }
}
