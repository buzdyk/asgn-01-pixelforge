<?php

namespace App\Actions\Generations;

use App\Credits\CreditLedger;
use App\Exceptions\Credits\NotEnoughCredits;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pricing\GenerationEstimator;
use Illuminate\Support\Facades\DB;

/**
 * Gives a new pending row a fresh estimate, saves it with a hold of its estimate_max and
 * dispatches its submit to Pixelforge after commit (ADR 0008, ADR 0011): the request never sends
 * the create. The one writer of the hold entry.
 */
class SubmitNewGeneration
{
    public function __construct(
        private readonly GenerationEstimator $estimator,
        private readonly CreditLedger $ledger,
    ) {}

    /**
     * @throws NotEnoughCredits when the balance is below the estimate_max: nothing is written
     */
    public function handle(Generation $generation): void
    {
        // Before the transaction: the estimate can fetch the price list.
        $estimate = $this->estimator->estimate($generation);

        $generation->estimate_min = $estimate->userMin;
        $generation->estimate_max = $estimate->userMax;

        DB::transaction(function () use ($generation): void {
            // Parallel submits of one user wait here, so each sees the holds of the ones before it.
            $user = User::query()->whereKey($generation->user_id)->lockForUpdate()->firstOrFail();
            $balance = $this->ledger->balance($user);

            if (! $this->ledger->covers($balance, $generation->estimate_max)) {
                throw NotEnoughCredits::for($balance, $generation->estimate_max);
            }

            $generation->save();
            $this->ledger->postHold($generation);

            SubmitGeneration::dispatch($generation->id)->afterCommit();
        });
    }
}
