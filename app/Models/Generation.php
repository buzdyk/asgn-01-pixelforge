<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A generation of one user, with the snapshot of its Pixelforge generation. The status, the
 * money columns and the Pixelforge fields are not fillable: only the code that owns them sets them.
 *
 * @property string $id Also the Idempotency-Key and metadata.local_id of the submit.
 * @property int $user_id
 * @property string|null $pixelforge_id
 * @property GenerationStatus $status
 * @property string $prompt
 * @property GenerationSize $size
 * @property GenerationQuality $quality
 * @property list<string> $reference_images
 * @property Money $estimate_min The low end of the estimated user charge (provider cost * 5 / 4).
 * @property Money $estimate_max The high end of the estimated user charge (provider cost * 5 / 4).
 * @property array<string, string>|null $rates USD per 1M tokens, as received.
 * @property array<string, int>|null $usage
 * @property Money|null $provider_cost
 * @property Money|null $user_charge
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property string|null $error_code
 * @property string|null $error_message
 * @property CarbonImmutable|null $queued_at The created_at of Pixelforge.
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at Succeeded or failed.
 * @property CarbonImmutable|null $rejected_at
 * @property CarbonImmutable|null $submit_outcome_unknown_at The first create of an unknown outcome: the row is never rejected after it.
 * @property CarbonImmutable|null $waiting_since The start of the first slot wait (ADR 0014).
 * @property CarbonImmutable|null $poll_failing_since The first poll failure of the current run of failures (ADR 0016).
 * @property CarbonImmutable|null $poll_next_at No poll before this time (ADR 0016).
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 * @property-read Charge|null $charge
 */
#[Fillable(['prompt', 'size', 'quality', 'reference_images'])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory, HasUuids;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => GenerationSize::class,
            'quality' => GenerationQuality::class,
            'reference_images' => 'array',
            'estimate_min' => MoneyCast::class,
            'estimate_max' => MoneyCast::class,
            'rates' => 'array',
            'usage' => 'array',
            'provider_cost' => MoneyCast::class,
            'user_charge' => MoneyCast::class,
            'image_url_expires_at' => 'datetime',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'submit_outcome_unknown_at' => 'datetime',
            'waiting_since' => 'datetime',
            'poll_failing_since' => 'datetime',
            'poll_next_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasOne<Charge, $this>
     */
    public function charge(): HasOne
    {
        return $this->hasOne(Charge::class);
    }
}
