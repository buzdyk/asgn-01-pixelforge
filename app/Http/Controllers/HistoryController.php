<?php

namespace App\Http\Controllers;

use App\Http\Resources\HistoryRowResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    /** The rows of one page of the history. */
    public const PER_PAGE = 20;

    /**
     * The generations of the user, newest first. The page polls this prop (ADR 0010), so it
     * stays one paginated query.
     */
    public function index(Request $request): Response
    {
        $generations = $request->user()
            ->generations()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('History', [
            'generations' => HistoryRowResource::collection($generations),
        ]);
    }
}
