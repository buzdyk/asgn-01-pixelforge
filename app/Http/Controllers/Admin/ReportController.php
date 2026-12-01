<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRangeRequest;
use App\Http\Resources\ReportChargeResource;
use App\Models\User;
use App\Reports\ChargeReport;
use App\Reports\ReportLine;
use App\Reports\UserReportLine;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    /** The rows of one page of the drill-down, as on the History page. */
    public const PER_PAGE = 20;

    public function __construct(private readonly ChargeReport $report) {}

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
        ]);
    }

    public function user(ReportRangeRequest $request, User $user): Response|RedirectResponse
    {
        $range = $request->range();
        $charges = $this->report->chargesOf($user, $range, self::PER_PAGE)->withQueryString();

        if ($charges->total() > 0 && $charges->currentPage() > $charges->lastPage()) {
            return to_route('admin.report.user', [$user, ...$range->toArray(), 'page' => $charges->lastPage()]);
        }

        return Inertia::render('admin/ReportUser', [
            'range' => $range->toArray(),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'anonymized' => $user->anonymized_at !== null,
            ],
            'totals' => $this->report->totals($range, $user)->toArray(),
            'charges' => ReportChargeResource::collection($charges),
        ]);
    }
}
