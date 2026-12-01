<?php

namespace App\Exceptions\Pricing;

use App\Enums\Pricing\TokenType;
use InvalidArgumentException;
use Throwable;

/**
 * A rate that the calculator cannot charge exactly: missing, not a decimal string, negative,
 * or not a whole multiple of 4 nanodollars per token (ADR 0002).
 */
final class InvalidRateException extends InvalidArgumentException
{
    public static function missing(TokenType $type): self
    {
        return new self(sprintf('The rate "%s" is missing.', $type->value));
    }

    public static function invalid(TokenType $type, mixed $value, string $reason, ?Throwable $previous = null): self
    {
        $shown = is_string($value) ? sprintf('"%s"', $value) : get_debug_type($value);

        return new self(sprintf('The rate "%s" of %s is refused: %s.', $type->value, $shown, $reason), previous: $previous);
    }
}
