<?php

namespace App\Http\Controllers;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationDetailResource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pricing\GenerationEstimator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * One generation of the user. The page polls this prop while the generation is in flight
     * (ADR 0010), so it stays one query by key, plus the exists query of its "Try again" copy,
     * and the price list of the cost of "Try again" when the row can retry.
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
     * Save a pending generation with a fresh estimate, and send it to Pixelforge in a queued job
     * (ADR 0008): the request never sends the create.
     */
    public function store(StoreGenerationRequest $request, GenerationEstimator $estimator): RedirectResponse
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

        $this->submit($request, $generation, $estimator);

        return to_route('history');
    }

    /**
     * "Try again" on a generation that failed with internal_error: submit one copy of its
     * params, by the same path as store. The unique index on retry_of_id allows one copy per
     * source, so a second retry, also a concurrent one, makes no row and dispatches no job.
     */
    public function retry(Request $request, Generation $generation, GenerationEstimator $estimator): RedirectResponse
    {
        Gate::authorize('view', $generation);

        abort_unless($generation->failedWithRetryableError(), 409);

        try {
            $this->submit($request, $generation->retryCopy(), $estimator);
        } catch (UniqueConstraintViolationException) {
            // The source already has its copy: the rollback also drops the job.
        }

        return to_route('history');
    }

    /**
     * Give the new pending row a fresh estimate, save it and dispatch its submit after commit. The
     * "Try again" cost of a row is the same estimate of its copy (HistoryRowResource).
     */
    private function submit(Request $request, Generation $generation, GenerationEstimator $estimator): void
    {
        $estimate = $estimator->estimate($request, $generation);

        $generation->estimate_min = $estimate->userMin;
        $generation->estimate_max = $estimate->userMax;

        DB::transaction(function () use ($generation): void {
            $generation->save();

            SubmitGeneration::dispatch($generation->id)->afterCommit();
        });
    }
}
