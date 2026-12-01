<?php

namespace App\Money;

use App\Exceptions\Money\InvalidMoney;
use App\Exceptions\Money\MoneyOverflow;
use JsonSerializable;

/**
 * An amount of USD as an integer count of nanodollars (1e-9 USD). See ADR 0002 and ADR 0004.
 */
final class Money implements JsonSerializable
{
    private const SCALE = 9;

    /** Nanodollars in one display step of $0.0001. */
    private const DISPLAY_STEP = 100_000;

    private function __construct(private readonly int $nanos) {}

    public static function ofNanos(mixed $nanos): self
    {
        if (! is_int($nanos)) {
            throw InvalidMoney::wrongType('int', $nanos);
        }

        return new self($nanos);
    }

    /**
     * Parses a plain decimal string such as "0.046125000", with string operations only.
     */
    public static function parse(mixed $decimal): self
    {
        if (! is_string($decimal)) {
            throw InvalidMoney::wrongType('string', $decimal);
        }

        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,9}))?$/D', $decimal, $matches) !== 1) {
            throw InvalidMoney::notADecimal($decimal);
        }

        $negative = $matches[1] === '-';
        $digits = ltrim($matches[2].str_pad($matches[3] ?? '', self::SCALE, '0'), '0');

        // The magnitude of PHP_INT_MIN is one more than PHP_INT_MAX.
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw MoneyOverflow::parsing($decimal);
        }

        $nanos = filter_var(($negative ? '-' : '').($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT);

        if (! is_int($nanos)) {
            throw MoneyOverflow::parsing($decimal);
        }

        return new self($nanos);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function nanos(): int
    {
        return $this->nanos;
    }

    public function add(Money $other): self
    {
        $a = $this->nanos;
        $b = $other->nanos;

        // Checked before the operation: an int overflow in PHP silently becomes a float.
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw MoneyOverflow::arithmetic('sum');
        }

        return new self($a + $b);
    }

    public function subtract(Money $other): self
    {
        $a = $this->nanos;
        $b = $other->nanos;

        if (($b < 0 && $a > PHP_INT_MAX + $b) || ($b > 0 && $a < PHP_INT_MIN + $b)) {
            throw MoneyOverflow::arithmetic('difference');
        }

        return new self($a - $b);
    }

    public function compare(Money $other): int
    {
        return $this->nanos <=> $other->nanos;
    }

    public function equals(Money $other): bool
    {
        return $this->nanos === $other->nanos;
    }

    public function isZero(): bool
    {
        return $this->nanos === 0;
    }

    public function isNegative(): bool
    {
        return $this->nanos < 0;
    }

    /**
     * The exact amount with 9 decimal places, e.g. "0.046125000".
     */
    public function toDecimal(): string
    {
        $digits = str_pad($this->magnitudeDigits(), self::SCALE + 1, '0', STR_PAD_LEFT);

        return $this->sign().substr($digits, 0, -self::SCALE).'.'.substr($digits, -self::SCALE);
    }

    /**
     * The exact amount for the admin and for debugging, e.g. "$0.046125000".
     */
    public function formatFull(): string
    {
        return $this->sign().'$'.ltrim($this->toDecimal(), '-');
    }

    /**
     * The amount for the screen: 4 decimal places, half-up, trailing zeros trimmed down to 2.
     */
    public function format(): string
    {
        $steps = intdiv($this->nanos, self::DISPLAY_STEP);
        $remainder = abs($this->nanos % self::DISPLAY_STEP);

        if ($remainder * 2 >= self::DISPLAY_STEP) {
            $steps += $this->isNegative() ? -1 : 1;
        }

        if ($steps === 0 && ! $this->isZero()) {
            return $this->isNegative() ? '> -$0.0001' : '< $0.0001';
        }

        $magnitude = abs($steps);
        $dollars = preg_replace('/\B(?=(\d{3})+$)/', ',', (string) intdiv($magnitude, 10_000));
        $cents = rtrim(str_pad((string) ($magnitude % 10_000), 4, '0', STR_PAD_LEFT), '0');

        return $this->sign().'$'.$dollars.'.'.str_pad($cents, 2, '0');
    }

    public function jsonSerialize(): string
    {
        return $this->toDecimal();
    }

    private function sign(): string
    {
        return $this->isNegative() ? '-' : '';
    }

    /**
     * The digits of the absolute value, without abs(), which overflows on PHP_INT_MIN.
     */
    private function magnitudeDigits(): string
    {
        return ltrim((string) $this->nanos, '-');
    }
}
