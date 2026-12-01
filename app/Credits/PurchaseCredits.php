<?php

namespace App\Credits;

use App\Enums\CreditEntryType;
use App\Enums\CreditPack;
use App\Models\CreditEntry;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A fake purchase of a pack (ASGN-39): one purchase entry, with no real payment. The unique index
 * on idempotency_key lets one key buy once, so a double click or a resend of the form is a no-op.
 */
final class PurchaseCredits
{
    public function __construct(private readonly CreditLedger $ledger) {}

    /**
     * The amount that the key bought: the pack of this call, or on a replayed key the amount of
     * the first purchase, whatever pack this call names. Null when the key is of another user.
     */
    public function handle(User $user, CreditPack $pack, string $idempotencyKey): ?Money
    {
        try {
            return DB::transaction(function () use ($user, $pack, $idempotencyKey): Money {
                // The balance changes with the row of its owner locked (ADR 0011).
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

                return $this->ledger->postPurchase($user, $pack->amount(), $idempotencyKey)->amount;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Only the key: a violation of another index is a defect.
            if (! str_contains($e->getMessage(), 'credit_entries_idempotency_key_unique')) {
                throw $e;
            }
        }

        return CreditEntry::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('user_id', $user->getKey())
            ->where('type', CreditEntryType::Purchase)
            ->first()
            ?->amount;
    }
}
