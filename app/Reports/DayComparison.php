<?php

namespace App\Reports;

use App\Money\Money;

/**
 * Our charges of one UTC day next to the usage that Pixelforge reports for it (ADR 0021). The
 * day matches when both the count and the cost are equal, the cost to the nanodollar.
 */
final readonly class DayComparison
{
    public bool $matches;

    /**
     * @param  string  $date  The UTC day, YYYY-MM-DD.
     */
    public function __construct(
        public string $date,
        public int $ourGenerations,
        public int $theirGenerations,
        public Money $ourCost,
        public Money $theirCost,
    ) {
        $this->matches = $ourGenerations === $theirGenerations && $ourCost->equals($theirCost);
    }

    /**
     * @return array{date: string, matches: bool, ours: array{generations: int, cost: string}, theirs: array{generations: int, cost: string}, diff: array{generations: int, cost: string}}
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'matches' => $this->matches,
            'ours' => ['generations' => $this->ourGenerations, 'cost' => $this->ourCost->formatFull()],
            'theirs' => ['generations' => $this->theirGenerations, 'cost' => $this->theirCost->formatFull()],
            'diff' => [
                'generations' => $this->ourGenerations - $this->theirGenerations,
                'cost' => self::signed($this->ourCost->subtract($this->theirCost)),
            ],
        ];
    }

    /** The difference with its sign: formatFull() gives a negative amount its '-' only. */
    private static function signed(Money $amount): string
    {
        return ($amount->isNegative() || $amount->isZero() ? '' : '+').$amount->formatFull();
    }
}
