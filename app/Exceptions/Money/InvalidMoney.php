<?php

namespace App\Exceptions\Money;

use InvalidArgumentException;

/**
 * An input that is not an exact amount of money: a wrong type, or a string that
 * is not a plain decimal with at most 9 decimal places.
 */
final class InvalidMoney extends InvalidArgumentException
{
    public static function wrongType(string $expected, mixed $value): self
    {
        return new self(sprintf('Expected %s, got %s.', $expected, get_debug_type($value)));
    }

    public static function notADecimal(string $value): self
    {
        return new self(sprintf('"%s" is not a decimal amount with at most 9 decimal places.', $value));
    }
}
