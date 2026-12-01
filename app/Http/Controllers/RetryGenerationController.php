<?php

namespace App\Http\Controllers;

use App\Actions\Generations\SubmitNewGeneration;
use App\Exceptions\Credits\NotEnoughCredits;
use App\Models\Generation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Try again" on a generation that failed with internal_error: submit one copy of its params, by
 * the same path as a new generation. The unique index on retry_of_id allows one copy per source,
 * so a second retry, also a concurrent one, makes no row and dispatches no job. A balance below
 * the estimate_max of the copy makes no copy: the page that sent it shows the refusal.
 */
class RetryGenerationController extends Controller
{
    public function __invoke(Generation $generation, SubmitNewGeneration $submit): RedirectResponse
    {
        Gate::authorize('view', $generation);

        abort_unless($generation->failedWithRetryableError(), 409);

        try {
            $submit->handle($generation->retryCopy());
        } catch (NotEnoughCredits) {
            return back()->withErrors(['credits' => NotEnoughCredits::MESSAGE]);
        } catch (UniqueConstraintViolationException) {
            // The source already has its copy: the rollback also drops the job.
        }

        return to_route('history');
    }
}
