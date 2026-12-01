<?php

namespace App\Credits;

use App\Enums\CreditEntryType;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use Illuminate\Http\Request;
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
        return $this->balanceOf($user->id);
    }

    /**
     * The balance that a page shows, read once per request and kept on it: the nav and each
     * "Try again" of a History page share one query. Never for a write: the submit reads the
     * balance with the row of the user locked.
     */
    public function shownBalance(Request $request, int $userId): Money
    {
        $key = self::class.'.balance.'.$userId;
        $balance = $request->attributes->get($key);

        if (! $balance instanceof Money) {
            $balance = $this->balanceOf($userId);
            $request->attributes->set($key, $balance);
        }

        return $balance;
    }

    /**
     * Whether a balance pays for work with this estimate max (ADR 0011): the one rule of the
     * submit, of the affordable flag of the live estimate and of the flag of "Try again".
     */
    public function covers(Money $balance, Money $estimateMax): bool
    {
        return $balance->compare($estimateMax) >= 0;
    }

    private function balanceOf(int $userId): Money
    {
        $sum = DB::scalar(
            'select coalesce(sum(amount), 0)::bigint from credit_entries where user_id = ?',
            [$userId],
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

    /**
     * The hold of the estimate_max of a new generation (ADR 0011). Call it in the transaction that
     * saves the pending row, with the row of the user locked.
     */
    public function postHold(Generation $generation): CreditEntry
    {
        $entry = new CreditEntry;
        $entry->user_id = $generation->user_id;
        $entry->type = CreditEntryType::Hold;
        $entry->amount = Money::zero()->subtract($generation->estimate_max);
        $entry->generation_id = $generation->id;
        $entry->save();

        return $entry;
    }

    /**
     * The hold of a generation, or null for a generation from before the holds.
     */
    public function holdOf(Generation $generation): ?CreditEntry
    {
        return CreditEntry::query()
            ->where('generation_id', $generation->id)
            ->where('type', CreditEntryType::Hold)
            ->first();
    }

    /**
     * The release of the full amount of a hold. Call it in the transaction of the terminal
     * transition: a second release for the generation fails at the unique index.
     */
    public function postRelease(CreditEntry $hold): CreditEntry
    {
        $entry = new CreditEntry;
        $entry->user_id = $hold->user_id;
        $entry->type = CreditEntryType::Release;
        $entry->amount = Money::zero()->subtract($hold->amount);
        $entry->generation_id = $hold->generation_id;
        $entry->save();

        return $entry;
    }
}
