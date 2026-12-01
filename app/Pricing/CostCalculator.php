<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;
use LogicException;
use OverflowException;

/**
 * Turns the usage and the rates of a generation into exact amounts. It does not decide
 * whether to charge: the caller does.
 */
final class CostCalculator
{
    /** The user pays the provider cost plus 25%: cost * 5 / 4 (ADR 0002). */
    private const MARKUP_NUMERATOR = 5;

    private const MARKUP_DENOMINATOR = 4;

    public function calculate(Usage $usage, Rates $rates): Cost
    {
        $providerCost = Money::zero();
        $lines = [];

        foreach (TokenType::cases() as $type) {
            $line = Money::ofNanos(self::multiply($usage->tokens($type), $rates->perTokenNanos($type)));
            $lines[$type->value] = $line;
            $providerCost = $providerCost->add($line);
        }

        return new Cost($providerCost, self::markUp($providerCost), $lines);
    }

    /** The user charge of a provider cost. */
    public static function markUp(Money $providerCost): Money
    {
        $marked = self::multiply($providerCost->nanos(), self::MARKUP_NUMERATOR);

        if ($marked % self::MARKUP_DENOMINATOR !== 0) {
            throw new LogicException('The markup of the provider cost leaves a remainder.');
        }

        return Money::ofNanos(intdiv($marked, self::MARKUP_DENOMINATOR));
    }

    /**
     * Multiplies two counts of 0 or more. Checked before the operation: an int overflow in PHP
     * silently becomes a float.
     */
    public static function multiply(int $a, int $b): int
    {
        if ($b !== 0 && $a > intdiv(PHP_INT_MAX, $b)) {
            throw new OverflowException('The cost is past the range of Money.');
        }

        return $a * $b;
    }
}
