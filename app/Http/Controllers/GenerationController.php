<?php

namespace App\Http\Controllers;

use App\Actions\Generations\SubmitNewGeneration;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Exceptions\Credits\NotEnoughCredits;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationDetailResource;
use App\Models\Generation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * One generation of the user. The page polls this prop while the generation is in flight
     * (ADR 0010), so it stays one query by key, plus the exists query of its "Try again" copy.
     * The cost of "Try again" reads the cached price list and makes no Pixelforge call.
     */
    public function show(Generation $generation): Response
    {
        Gate::authorize('view', $generation);

        $generation->loadExists('retry');

        return Inertia::render('GenerationShow', [
            'generation' => new GenerationDetailResource($generation),
        ]);
    }

    /**
     * Save a pending generation with a fresh estimate and a hold of its max, and send it to
     * Pixelforge in a queued job (ADR 0008, ADR 0011): the request never sends the create.
     */
    public function store(StoreGenerationRequest $request, SubmitNewGeneration $submit): RedirectResponse
    {
        /** @var list<string> $referenceImages */
        $referenceImages = array_values($request->validated('reference_images', []));

        $generation = new Generation([
            'prompt' => $request->validated('prompt'),
            'size' => GenerationSize::from($request->validated('size')),
            'quality' => GenerationQuality::from($request->validated('quality')),
            'reference_images' => $referenceImages,
        ]);
        $generation->user_id = $request->user()->id;

        try {
            $submit->handle($generation);
        } catch (NotEnoughCredits) {
            return back()->withErrors(['credits' => NotEnoughCredits::MESSAGE]);
        }

        return to_route('history');
    }
}
