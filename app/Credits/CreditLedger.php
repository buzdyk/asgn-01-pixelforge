<?php

namespace App\Credits;

use App\Enums\CreditEntryType;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The credits of a user (ADR 0011): the balance is the SQL sum of the entries, with no cached
 * column, and each change is a new entry.
 */
final class CreditLedger
{
    public function balance(User $user): Money
    {
        $sum = DB::scalar(
            'select coalesce(sum(amount), 0)::bigint from credit_entries where user_id = ?',
            [$user->getKey()],
        );

        // A driver may return a bigint as a string of digits.
        $nanos = is_int($sum) ? $sum : filter_var($sum, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if ($nanos === null) {
            throw new UnexpectedValueException('The balance sum is not an integer.');
        }

        return Money::ofNanos($nanos);
    }

    /**
     * The purchase entry of a pack. Call it in a transaction with the row of the user locked: a
     * second purchase with the key fails at the unique index.
     */
    public function postPurchase(User $user, Money $amount, string $idempotencyKey): CreditEntry
    {
        $entry = new CreditEntry;
        $entry->user_id = $user->id;
        $entry->type = CreditEntryType::Purchase;
        $entry->amount = $amount;
        $entry->idempotency_key = $idempotencyKey;
        $entry->save();

        return $entry;
    }

    /**
     * The charge entry of a saved charges row. Call it in the transaction that saved the row: a
     * second charge for the generation fails at the unique index.
     */
    public function postCharge(Charge $charge): CreditEntry
    {
        $entry = new CreditEntry;
        $entry->user_id = $charge->user_id;
        $entry->type = CreditEntryType::Charge;
        $entry->amount = Money::zero()->subtract($charge->user_charge);
        $entry->generation_id = $charge->generation_id;
        $entry->charge_id = $charge->id;
        $entry->save();

        return $entry;
    }
}
