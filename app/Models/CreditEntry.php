<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\CreditEntryType;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the credits of a user (ADR 0011). Append-only: the database refuses an update
 * and a delete.
 *
 * @property int $id
 * @property int $user_id
 * @property CreditEntryType $type
 * @property Money $amount Signed: a purchase or a release adds, a hold or a charge subtracts.
 * @property string|null $generation_id
 * @property int|null $charge_id
 * @property string|null $idempotency_key
 * @property CarbonImmutable|null $created_at
 * @property-read User $user
 */
class CreditEntry extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CreditEntryType::class,
            'amount' => MoneyCast::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
