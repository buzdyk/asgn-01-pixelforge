<?php

namespace App\Exceptions\Money;

use OverflowException;

/**
 * An amount past the range of a signed 64-bit count of nanodollars.
 */
final class MoneyOverflow extends OverflowException
{
    public static function parsing(string $value): self
    {
        return new self(sprintf('"%s" is past the range of Money.', $value));
    }

    public static function arithmetic(string $operation): self
    {
        return new self(sprintf('The %s is past the range of Money.', $operation));
    }
}
