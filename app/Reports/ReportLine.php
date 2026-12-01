<?php

namespace App\Reports;

use App\Money\Money;
use UnexpectedValueException;

/**
 * The sums of a set of charges: a day, a user, or the whole range. Profit is the user charge
 * minus the provider cost.
 */
final readonly class ReportLine
{
    public function __construct(
        public int $generations,
        public Money $charged,
        public Money $providerCost,
    ) {}

    public static function empty(): self
    {
        return new self(0, Money::zero(), Money::zero());
    }

    /**
     * A row of a grouped sum, as the database returns it: each sum cast to bigint, so it arrives
     * as an int and never passes through a float.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            self::int($row->generations ?? null),
            Money::ofNanos(self::int($row->charged ?? null)),
            Money::ofNanos(self::int($row->provider_cost ?? null)),
        );
    }

    public function profit(): Money
    {
        return $this->charged->subtract($this->providerCost);
    }

    public function add(self $other): self
    {
        return new self(
            $this->generations + $other->generations,
            $this->charged->add($other->charged),
            $this->providerCost->add($other->providerCost),
        );
    }

    /**
     * @return array{generations: int, charged: string, providerCost: string, profit: string}
     */
    public function toArray(): array
    {
        return [
            'generations' => $this->generations,
            'charged' => $this->charged->formatFull(),
            'providerCost' => $this->providerCost->formatFull(),
            'profit' => $this->profit()->formatFull(),
        ];
    }

    /**
     * A bigint as the driver returns it: an int, or a string of digits from a driver that
     * returns one. FILTER_VALIDATE_INT refuses a string past the int range, and nothing here
     * goes through a float.
     */
    private static function int(mixed $value): int
    {
        if (is_string($value)) {
            $value = filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        }

        if (! is_int($value)) {
            throw new UnexpectedValueException('A sum of the report is not a bigint.');
        }

        return $value;
    }
}
