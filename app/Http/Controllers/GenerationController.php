<?php

namespace App\Http\Controllers;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationDetailResource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pricing\CostEstimator;
use App\Pricing\PricingCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * One generation of the user. The page polls this prop while the generation is in flight
     * (ADR 0010), so it stays one query by key.
     */
    public function show(Generation $generation): Response
    {
        Gate::authorize('view', $generation);

        return Inertia::render('GenerationShow', [
            'generation' => new GenerationDetailResource($generation),
        ]);
    }

    /**
     * Save a pending generation with a fresh estimate, and send it to Pixelforge in a queued job
     * (ADR 0008): the request never sends the create.
     */
    public function store(StoreGenerationRequest $request, PricingCatalog $catalog, CostEstimator $estimator): RedirectResponse
    {
        /** @var list<string> $referenceImages */
        $referenceImages = array_values($request->validated('reference_images', []));

        $generation = new Generation([
            'prompt' => $request->validated('prompt'),
            'size' => GenerationSize::from($request->validated('size')),
            'quality' => GenerationQuality::from($request->validated('quality')),
            'reference_images' => $referenceImages,
        ]);

        $estimate = $estimator->estimate($catalog->current(), $generation->prompt, $generation->size, $generation->quality, count($referenceImages));

        $generation->user_id = $request->user()->id;
        $generation->estimate_min = $estimate->userMin;
        $generation->estimate_max = $estimate->userMax;

        DB::transaction(function () use ($generation): void {
            $generation->save();

            SubmitGeneration::dispatch($generation->id)->afterCommit();
        });

        return to_route('history');
    }
}
