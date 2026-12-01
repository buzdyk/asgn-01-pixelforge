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
 * @property CarbonImmutable|null $create_sent_at Set before each create and cleared after its answer: set at the start of a job, the create got no recorded answer.
 * @property CarbonImmutable|null $waiting_since The start of the first slot wait (ADR 0014).
 * @property CarbonImmutable|null $poll_failing_since The first poll failure of the current run of failures (ADR 0016).
 * @property CarbonImmutable|null $poll_next_at No poll before this time (ADR 0016).
 * @property string|null $retry_of_id The source row of a "Try again" copy; at most one copy per source.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 * @property-read Charge|null $charge
 * @property-read Generation|null $retry The "Try again" copy of this row.
 * @property-read bool $retry_exists Set by withExists('retry') or loadExists('retry').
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
            'create_sent_at' => 'datetime',
            'waiting_since' => 'datetime',
            'poll_failing_since' => 'datetime',
            'poll_next_at' => 'datetime',
        ];
    }

    /**
     * Only a failure of the provider side gets a "Try again": the same params can succeed.
     */
    public function failedWithRetryableError(): bool
    {
        return $this->status === GenerationStatus::Failed && $this->error_code === 'internal_error';
    }

    /**
     * The unsaved "Try again" copy of this row: its params, its user, and this row as its source.
     */
    public function retryCopy(): self
    {
        $copy = new self([
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,
        ]);
        $copy->user_id = $this->user_id;
        $copy->retry_of_id = $this->id;

        return $copy;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The "Try again" copy of this row: at most one, by the unique index on retry_of_id.
     *
     * @return HasOne<Generation, $this>
     */
    public function retry(): HasOne
    {
        return $this->hasOne(Generation::class, 'retry_of_id');
    }

    /**
     * @return HasOne<Charge, $this>
     */
    public function charge(): HasOne
    {
        return $this->hasOne(Charge::class);
    }
}
