<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Money\Money;
use OverflowException;

/**
 * Turns the usage and the rates of a generation into exact amounts. It does not decide
 * whether to charge: the caller does.
 */
final class CostCalculator
{
    /** The user pays the provider cost plus 25%: cost * 5 / 4, rounded half up to the nanodollar (ADR 0002). */
    private const MARKUP_NUMERATOR = 5;

    private const MARKUP_DENOMINATOR = 4;

    public function calculate(Usage $usage, Rates $rates): Cost
    {
        $providerCost = Money::zero();
        $userCharge = Money::zero();
        $lines = [];

        foreach (TokenType::cases() as $type) {
            $line = Money::ofNanos(self::multiply($usage->tokens($type), $rates->perTokenNanos($type)));
            $lines[$type->value] = $line;
            $providerCost = $providerCost->add($line);
            $userCharge = $userCharge->add(self::markUp($line));
        }

        // The user charge is the sum of the marked-up lines, so the lines the user sees add up to
        // it exactly. Each line rounds by at most half a nanodollar.
        return new Cost($providerCost, $userCharge, $lines);
    }

    /** The user amount of a provider amount: * 5 / 4, rounded half up to the nanodollar. */
    public static function markUp(Money $providerCost): Money
    {
        $marked = self::multiply($providerCost->nanos(), self::MARKUP_NUMERATOR);
        $whole = intdiv($marked, self::MARKUP_DENOMINATOR);
        $remainder = $marked % self::MARKUP_DENOMINATOR;

        return Money::ofNanos($remainder * 2 >= self::MARKUP_DENOMINATOR ? $whole + 1 : $whole);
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
