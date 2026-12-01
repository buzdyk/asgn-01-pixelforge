<?php

namespace App\Actions\Generations;

use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pricing\GenerationEstimator;
use Illuminate\Support\Facades\DB;

/**
 * Gives a new pending row a fresh estimate, saves it and dispatches its submit to Pixelforge
 * after commit (ADR 0008): the request never sends the create. A new generation and the copy of
 * "Try again" take this one path.
 */
class SubmitNewGeneration
{
    public function __construct(private readonly GenerationEstimator $estimator) {}

    public function handle(Generation $generation): void
    {
        $estimate = $this->estimator->estimate($generation);

        $generation->estimate_min = $estimate->userMin;
        $generation->estimate_max = $estimate->userMax;

        DB::transaction(function () use ($generation): void {
            $generation->save();

            SubmitGeneration::dispatch($generation->id)->afterCommit();
        });
    }
}
