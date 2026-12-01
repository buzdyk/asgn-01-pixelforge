<?php

namespace App\Reports;

use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;

/**
 * A range of UTC days, both inclusive (ADR 0021). A charge is in the range when the UTC date of
 * its completed_at is.
 */
final readonly class ReportRange
{
    /** The count of days of the default range, today included. */
    public const DEFAULT_DAYS = 30;

    /** The most days a range may have. */
    public const MAX_DAYS = 366;

    public CarbonImmutable $from;

    public CarbonImmutable $to;

    public function __construct(CarbonImmutable $from, CarbonImmutable $to)
    {
        $this->from = $from->utc()->startOfDay();
        $this->to = $to->utc()->startOfDay();
    }

    /**
     * The range of the given dates, a missing one from the default: today (UTC) for to, 29 days
     * before today for from.
     */
    public static function of(?string $from, ?string $to): self
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return new self(
            $from === null ? $today->subDays(self::DEFAULT_DAYS - 1) : self::date($from),
            $to === null ? $today : self::date($to),
        );
    }

    public static function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')
            ?: throw new \InvalidArgumentException("Not a date: {$date}");
    }

    /** The count of days, both ends included; 0 or less when from is after to. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to, false) + 1;
    }

    /** The first instant of the range. */
    public function start(): CarbonImmutable
    {
        return $this->from;
    }

    /** The first instant after the range: completed_at must be before it. */
    public function end(): CarbonImmutable
    {
        return $this->to->addDay();
    }

    /**
     * Each date of the range, oldest first, as YYYY-MM-DD.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        $dates = [];

        foreach (CarbonPeriodImmutable::create($this->from, $this->to) as $day) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString()];
    }
}
