<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ChargeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The charge of one succeeded generation: at most one per generation.
 *
 * @property int $id
 * @property string $generation_id
 * @property int $user_id
 * @property Money $provider_cost
 * @property Money $user_charge
 * @property CarbonImmutable $completed_at The completed_at of Pixelforge.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Generation $generation
 * @property-read User $user
 */
class Charge extends Model
{
    /** @use HasFactory<ChargeFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider_cost' => MoneyCast::class,
            'user_charge' => MoneyCast::class,
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
