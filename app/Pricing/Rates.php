<?php

namespace App\Pricing;

use App\Enums\Pricing\TokenType;
use App\Exceptions\Money\InvalidMoney;
use App\Exceptions\Money\MoneyOverflow;
use App\Exceptions\Pricing\InvalidRateException;
use App\Money\Money;

/**
 * The rates of one generation, fixed when it was created, as nanodollars per token.
 */
final class Rates
{
    /** The rates are in USD per 1M tokens. */
    private const TOKENS_PER_RATE = 1_000_000;

    /** Each per-token rate is a multiple of 4, so the 25% markup never rounds (ADR 0002). */
    private const MARKUP_DIVISOR = 4;

    /** @param array<string, int> $perTokenNanos keyed by TokenType value */
    private function __construct(private readonly array $perTokenNanos) {}

    /**
     * @param  array<mixed>  $rates  the generation's `rates`: USD per 1M tokens, decimal strings
     *
     * @throws InvalidRateException
     */
    public static function fromArray(array $rates): self
    {
        $perTokenNanos = [];

        foreach (TokenType::cases() as $type) {
            if (! array_key_exists($type->value, $rates)) {
                throw InvalidRateException::missing($type);
            }

            $perTokenNanos[$type->value] = self::parse($type, $rates[$type->value]);
        }

        return new self($perTokenNanos);
    }

    public function perTokenNanos(TokenType $type): int
    {
        return $this->perTokenNanos[$type->value];
    }

    private static function parse(TokenType $type, mixed $value): int
    {
        try {
            $perMillion = Money::parse($value)->nanos();
        } catch (InvalidMoney $e) {
            throw InvalidRateException::invalid($type, $value, 'it is not a decimal string with at most 9 decimal places', $e);
        } catch (MoneyOverflow $e) {
            throw InvalidRateException::invalid($type, $value, 'it is past the range of Money', $e);
        }

        if (is_string($value) && str_starts_with($value, '-')) {
            throw InvalidRateException::invalid($type, $value, 'it is negative');
        }

        if ($perMillion % self::TOKENS_PER_RATE !== 0) {
            throw InvalidRateException::invalid($type, $value, 'it is not a whole number of nanodollars per token');
        }

        $perToken = intdiv($perMillion, self::TOKENS_PER_RATE);

        if ($perToken % self::MARKUP_DIVISOR !== 0) {
            throw InvalidRateException::invalid($type, $value, 'it is not a multiple of 4 nanodollars per token');
        }

        return $perToken;
    }
}
