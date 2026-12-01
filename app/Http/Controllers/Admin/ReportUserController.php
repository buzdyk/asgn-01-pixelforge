<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRangeRequest;
use App\Http\Resources\ReportChargeResource;
use App\Models\User;
use App\Reports\ChargeReport;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The drill-down of the admin report: the charges of one user in the range (ADR 0022: an action
 * that is not a resource method is an invokable controller of its own).
 */
class ReportUserController extends Controller
{
    /** The rows of one page of the drill-down, as on the History page. */
    public const PER_PAGE = 20;

    public function __construct(private readonly ChargeReport $report) {}

    public function __invoke(ReportRangeRequest $request, User $user): Response|RedirectResponse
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
