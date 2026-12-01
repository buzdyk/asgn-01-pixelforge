<?php

namespace App\Exceptions\Credits;

use App\Money\Money;
use RuntimeException;

/**
 * The balance of the user does not cover the estimate_max of a submit (ADR 0011): the submit
 * writes nothing.
 */
final class NotEnoughCredits extends RuntimeException
{
    /** The error of the refused submit, under the credits key. */
    public const MESSAGE = 'Not enough credits.';

    public static function for(Money $balance, Money $estimateMax): self
    {
        return new self(sprintf(
            'The balance %s does not cover the estimate max %s.',
            $balance->formatFull(),
            $estimateMax->formatFull(),
        ));
    }
}
