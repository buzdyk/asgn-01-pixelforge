<?php

namespace App\Http\Controllers;

use App\Http\Resources\HistoryRowResource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    /** The rows of one page of the history. */
    public const PER_PAGE = 20;

    /**
     * The generations of the user, newest first. The page polls this prop (ADR 0010), so it
     * stays one paginated query (the exists of each "Try again" copy is a subquery of it). When a
     * row can retry, the price list of its cost is read once for the page (GenerationEstimator),
     * not once per row. A page past the end redirects to the last page, so a stale page number
     * does not show a list that looks empty.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $generations = $request->user()
            ->generations()
            ->withExists('retry')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        if ($generations->total() > 0 && $generations->currentPage() > $generations->lastPage()) {
            return to_route('history', ['page' => $generations->lastPage()]);
        }

        return Inertia::render('History', [
            'generations' => HistoryRowResource::collection($generations),
        ]);
    }
}
