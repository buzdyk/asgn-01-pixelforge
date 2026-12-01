<?php

namespace App\Http\Controllers;

use App\Credits\PurchaseCredits;
use App\Http\Requests\PurchaseCreditsRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Buy credits (ASGN-39): a fake purchase of a fixed pack, with no real payment. A resend of the
 * same key buys nothing more and gets the answer of the first purchase; the key of another user
 * is refused.
 */
class CreditPurchaseController extends Controller
{
    public function __invoke(PurchaseCreditsRequest $request, PurchaseCredits $purchase): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $added = $purchase->handle($user, $request->pack(), $request->string('idempotency_key')->toString());

        if ($added === null) {
            throw ValidationException::withMessages(['idempotency_key' => 'Close the dialog and open it again.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Added {$added->format()} to your balance."]);

        return back(303);
    }
}
