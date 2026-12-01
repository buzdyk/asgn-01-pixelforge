<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use InvalidArgumentException;

/**
 * The token counts of one finished generation.
 */
final class Usage
{
    /** @param array<string, int> $tokens keyed by TokenType value */
    private function __construct(private readonly array $tokens) {}

    /**
     * @param  array<mixed>  $usage  the generation's `usage`
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $usage): self
    {
        $tokens = [];

        foreach (TokenType::cases() as $type) {
            $count = $usage[$type->value] ?? null;

            if (! is_int($count) || $count < 0) {
                throw new InvalidArgumentException(sprintf(
                    'The usage "%s" must be an int of 0 or more, got %s.',
                    $type->value,
                    is_int($count) ? $count : get_debug_type($count),
                ));
            }

            $tokens[$type->value] = $count;
        }

        return new self($tokens);
    }

    public function tokens(TokenType $type): int
    {
        return $this->tokens[$type->value];
    }
}
