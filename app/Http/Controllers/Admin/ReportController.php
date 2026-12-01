<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRangeRequest;
use App\Reports\ChargeReport;
use App\Reports\ReportLine;
use App\Reports\UsageComparison;
use App\Reports\UserReportLine;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ChargeReport $report,
    ) {}

    public function index(ReportRangeRequest $request): Response
    {
        $range = $request->range();
        $days = $this->report->days($range);

        return Inertia::render('admin/Report', [
            'range' => $range->toArray(),
            'days' => array_map(
                fn (string $date, ReportLine $line): array => ['date' => $date, ...$line->toArray()],
                array_keys($days),
                array_values($days),
            ),
            'users' => array_map(fn (UserReportLine $line): array => $line->toArray(), $this->report->users($range)),
            'totals' => array_reduce($days, fn (ReportLine $sum, ReportLine $line) => $sum->add($line), ReportLine::empty())->toArray(),
            // Deferred: a slow or failed call to Pixelforge does not hold up the report. Resolved
            // in the closure, so the driver of Pixelforge is built only on the deferred load.
            'usageComparison' => Inertia::defer(fn (): array => app(UsageComparison::class)->forReport($range)),
        ]);
    }
}
