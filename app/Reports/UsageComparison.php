<?php

namespace App\Reports;

use App\Exceptions\Money\InvalidMoney;
use App\Exceptions\Money\MoneyOverflow;
use App\Exceptions\Pixelforge\PixelforgeException;
use App\Exceptions\Pixelforge\PixelforgeNotConfigured;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Money\Money;
use App\Pixelforge\Data\UsageDay;
use App\Pixelforge\Pixelforge;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Our charges per UTC day next to GET /v1/usage of Pixelforge, which groups the same succeeded
 * generations by the same UTC day of completion (ADR 0021). Each day of the range must come back
 * exactly once: a missing day is an error, never a zero.
 */
class UsageComparison
{
    /** The most days of one call of GET /v1/usage, both ends included. */
    public const MAX_DAYS_PER_CALL = 92;

    /**
     * The error of each call whose error is retryable() (ADR 0008): a rate, concurrency or load
     * limit, any other 5xx, or a failed connection.
     */
    public const BUSY = 'Pixelforge is busy, try again.';

    public const FAILED = "Pixelforge's usage could not load.";

    /** The driver of Pixelforge comes from the container on the first call, so a missing config is an error of the call. */
    public function __construct(
        private readonly Container $container,
        private readonly ChargeReport $report,
    ) {}

    /**
     * Each UTC day from the day of $start to the day of $end, both inclusive, oldest first.
     *
     * @return list<DayComparison>
     *
     * @throws PixelforgeException when a call to Pixelforge fails.
     * @throws PixelforgeNotConfigured when the driver of Pixelforge is not configured.
     * @throws UnexpectedValueException when the answer misses a day, has a day outside the range
     *                                  or twice, or has a cost that is not an exact amount.
     */
    public function compare(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $range = new ReportRange($start, $end);
        $theirs = $this->theirDays($range);

        $days = [];

        foreach ($this->report->days($range) as $date => $ours) {
            $their = $theirs[$date] ?? throw new UnexpectedValueException("Pixelforge's usage has no entry for {$date}.");

            $days[] = new DayComparison(
                $date,
                $ours->generations,
                $their->generations,
                $ours->providerCost,
                self::cost($their),
            );
        }

        return $days;
    }

    /**
     * The usageComparison prop of the admin report: the days, or the error that the page shows
     * in their place. A failed call is logged with its code and status, never with the key.
     *
     * @return array{days: list<array{date: string, matches: bool, ours: array{generations: int, cost: string}, theirs: array{generations: int, cost: string}, diff: array{generations: int, cost: string}}>}|array{error: string}
     */
    public function forReport(ReportRange $range): array
    {
        try {
            return ['days' => array_map(
                fn (DayComparison $day): array => $day->toArray(),
                $this->compare($range->from, $range->to),
            )];
        } catch (PixelforgeNotConfigured $e) {
            Log::error("Pixelforge's usage could not load for the admin report.", [
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return ['error' => self::FAILED];
        } catch (PixelforgeException $e) {
            Log::warning("Pixelforge's usage could not load for the admin report.", [
                'exception' => $e::class,
                'code' => $e instanceof PixelforgeRequestFailed ? $e->errorCode : null,
                'status' => $e instanceof PixelforgeRequestFailed ? $e->status : null,
                'retryable' => $e->retryable(),
            ]);

            return ['error' => $e->retryable() ? self::BUSY : self::FAILED];
        } catch (UnexpectedValueException $e) {
            Log::warning("Pixelforge's usage could not load for the admin report.", [
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return ['error' => self::FAILED];
        }
    }

    /**
     * The usage of each day of the range, by date, from one call per at most 92 days.
     *
     * @return array<string, UsageDay>
     */
    private function theirDays(ReportRange $range): array
    {
        $pixelforge = $this->container->make(Pixelforge::class);
        $days = [];
        $from = $range->from;

        while ($from <= $range->to) {
            $to = $from->addDays(self::MAX_DAYS_PER_CALL - 1)->min($range->to);
            $chunk = new ReportRange($from, $to);
            $expected = array_flip($chunk->dates());

            foreach ($pixelforge->getUsage($from, $to)->days as $day) {
                $date = $day->date?->utc()->toDateString()
                    ?? throw new UnexpectedValueException("Pixelforge's usage has an entry with no date.");

                if (! isset($expected[$date])) {
                    throw new UnexpectedValueException("Pixelforge's usage has {$date}, outside {$from->toDateString()} to {$to->toDateString()}.");
                }

                if (isset($days[$date])) {
                    throw new UnexpectedValueException("Pixelforge's usage has {$date} twice.");
                }

                $days[$date] = $day;
            }

            $from = $to->addDay();
        }

        return $days;
    }

    private static function cost(UsageDay $day): Money
    {
        try {
            return Money::parse($day->costUsd);
        } catch (InvalidMoney|MoneyOverflow $e) {
            throw new UnexpectedValueException("Pixelforge's usage has a cost that is not an exact amount: {$e->getMessage()}", 0, $e);
        }
    }
}
