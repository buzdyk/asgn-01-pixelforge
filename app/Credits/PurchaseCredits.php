<?php

namespace App\Credits;

use App\Enums\CreditPack;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A fake purchase of a pack (ASGN-39): one purchase entry, with no real payment. The unique index
 * on idempotency_key lets one key buy once, so a double click or a resend of the form is a no-op.
 */
final class PurchaseCredits
{
    public function __construct(private readonly CreditLedger $ledger) {}

    public function handle(User $user, CreditPack $pack, string $idempotencyKey): void
    {
        try {
            DB::transaction(function () use ($user, $pack, $idempotencyKey): void {
                // The balance changes with the row of its owner locked (ADR 0011).
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

                $this->ledger->postPurchase($user, $pack->amount(), $idempotencyKey);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Only the key: a violation of another index is a defect.
            if (! str_contains($e->getMessage(), 'credit_entries_idempotency_key_unique')) {
                throw $e;
            }
        }
    }
}
