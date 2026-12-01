<?php

namespace App\Http\Controllers;

use App\Credits\PurchaseCredits;
use App\Http\Requests\PurchaseCreditsRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Buy credits (ASGN-39): a fake purchase of a fixed pack, with no real payment. A resend of the
 * same key buys nothing more and gets the same answer.
 */
class CreditPurchaseController extends Controller
{
    public function __invoke(PurchaseCreditsRequest $request, PurchaseCredits $purchase): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $pack = $request->pack();

        $purchase->handle($user, $pack, $request->string('idempotency_key')->toString());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Added {$pack->amount()->format()} to your balance."]);

        return back(303);
    }
}
