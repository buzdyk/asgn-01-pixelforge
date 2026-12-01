<?php

namespace App\Reports;

use App\Models\Charge;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What the users were charged, what Pixelforge charged us, and the profit, for a range of UTC
 * days (ADR 0020). It reads only the charges table: one row per succeeded generation (ADR 0005).
 * A day is the UTC date of the completed_at of Pixelforge. The sums run in SQL on the bigint
 * nanodollars, each cast back to bigint so it reaches Money as an int (ADR 0002).
 */
class ChargeReport
{
    private const SUMS = 'count(*) as generations, '
        .'coalesce(sum(charges.user_charge), 0)::bigint as charged, '
        .'coalesce(sum(charges.provider_cost), 0)::bigint as provider_cost';

    /**
     * Each day of the range, oldest first, keyed by its date; a day with no charge has zero sums.
     *
     * @return array<string, ReportLine>
     */
    public function days(ReportRange $range): array
    {
        $rows = $this->charges($range)
            ->selectRaw("to_char(charges.completed_at, 'YYYY-MM-DD') as day, ".self::SUMS)
            ->groupByRaw('1')
            ->get()
            ->keyBy('day');

        $days = [];

        foreach ($range->dates() as $date) {
            $row = $rows->get($date);
            $days[$date] = $row === null ? ReportLine::empty() : ReportLine::fromRow($row);
        }

        return $days;
    }

    /**
     * Each user with a charge in the range, by charged descending, then by ID.
     *
     * @return list<UserReportLine>
     */
    public function users(ReportRange $range): array
    {
        return array_values($this->charges($range)
            ->join('users', 'users.id', '=', 'charges.user_id')
            ->select('users.id', 'users.name', 'users.email')
            ->selectRaw('users.anonymized_at is not null as anonymized, '.self::SUMS)
            ->groupBy('users.id')
            ->orderByDesc('charged')
            ->orderBy('users.id')
            ->get()
            ->map(fn (object $row): UserReportLine => new UserReportLine(
                self::int($row->id ?? null),
                self::string($row->name ?? null),
                self::string($row->email ?? null),
                ($row->anonymized ?? null) === true,
                ReportLine::fromRow($row),
            ))
            ->all());
    }

    /** The sums of the range, of one user when given. */
    public function totals(ReportRange $range, ?User $user = null): ReportLine
    {
        $row = $this->charges($range)
            ->when($user !== null, fn (QueryBuilder $query) => $query->where('charges.user_id', $user?->id))
            ->selectRaw(self::SUMS)
            ->first();

        return $row === null ? ReportLine::empty() : ReportLine::fromRow($row);
    }

    /**
     * The charges of one user in the range, newest completed_at first, with their generations.
     *
     * @return LengthAwarePaginator<int, Charge>
     */
    public function chargesOf(User $user, ReportRange $range, int $perPage): LengthAwarePaginator
    {
        return Charge::query()
            ->with('generation')
            ->where('user_id', $user->id)
            ->tap(fn (Builder $query) => $this->inRange($query->getQuery(), $range))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    private function charges(ReportRange $range): QueryBuilder
    {
        return $this->inRange(DB::table('charges'), $range);
    }

    /**
     * A half-open range on completed_at, so the index on it serves the query.
     */
    private function inRange(QueryBuilder $query, ReportRange $range): QueryBuilder
    {
        return $query
            ->where('charges.completed_at', '>=', $range->start())
            ->where('charges.completed_at', '<', $range->end());
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : throw new \UnexpectedValueException('Not an int.');
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new \UnexpectedValueException('Not a string.');
    }
}
