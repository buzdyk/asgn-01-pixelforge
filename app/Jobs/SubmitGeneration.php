<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Pixelforge\Errors\ContentPolicyViolation;
use App\Pixelforge\Errors\DailyLimitExceeded;
use App\Pixelforge\Errors\IdempotencyKeyReused;
use App\Pixelforge\Errors\Overloaded;
use App\Pixelforge\Errors\RateLimitExceeded;
use App\Pixelforge\Errors\ValidationFailed;
use App\Pixelforge\GenerationSync;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\PixelforgeException;
use App\Pixelforge\PixelforgeRequestFailed;
use App\Pixelforge\RetryPolicy;
use App\Pixelforge\UnknownGeneration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Sends a pending generation to Pixelforge, with its id as the Idempotency-Key and
 * metadata.local_id, so a retry or a resend replays the same generation (ADR 0007). A retryable
 * error releases the job with the delay of the RetryPolicy (ADR 0012). The row becomes rejected
 * only when no create of it had an unknown outcome and the last answer proves Pixelforge created
 * nothing (ADR 0008): after an unknown outcome it stays pending, for a resend with the same key.
 */
final class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public const BUSY = 'The provider is busy. Try again in a minute.';

    public const CONTENT_POLICY = "This prompt was blocked by the provider's content policy.";

    public const DAILY_LIMIT = 'Daily limit reached. Try again after 00:00 UTC.';

    public const GENERIC = 'Something went wrong on our side. You were not charged.';

    /**
     * Any exception fails the job at once: only the RetryPolicy decides on a retry, by release().
     */
    public int $maxExceptions = 1;

    public function __construct(public readonly string $generationId) {}

    /**
     * As many tries as the RetryPolicy allows, so the queue never stops the job before the policy.
     */
    public function tries(): int
    {
        return config()->integer('services.pixelforge.retry.max_attempts');
    }

    public function handle(Pixelforge $pixelforge, GenerationSync $sync, RetryPolicy $policy): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation?->status !== GenerationStatus::Pending) {
            return;
        }

        $params = new CreateGenerationParams(
            prompt: $generation->prompt,
            size: $generation->size,
            quality: $generation->quality,
            referenceImages: $generation->reference_images,
            metadata: ['local_id' => $generation->id],
        );

        try {
            $snapshot = $pixelforge->createGeneration($params, $generation->id);
        } catch (UnexpectedValueException $e) {
            // A 2xx that does not map: Pixelforge created the generation.
            self::markOutcomeUnknown($generation);

            throw $e;
        } catch (PixelforgeException $e) {
            if (self::outcomeUnknown($e)) {
                self::markOutcomeUnknown($generation);
            }

            $delay = $policy->delay($e, $this->attempts());

            if ($delay !== null) {
                $this->release($delay);
            } else {
                $this->giveUp($generation, $sync, $e);
            }

            return;
        }

        try {
            $sync->apply($snapshot);
        } catch (UnknownGeneration $e) {
            // A 202 of no known row: Pixelforge created a generation that the sync could not tie to the row.
            self::markOutcomeUnknown($generation);

            throw $e;
        }
    }

    /**
     * The job lands in failed_jobs; the row stays pending, for a resend with the same key.
     */
    public function failed(?Throwable $e): void
    {
        Log::error('The submit of a generation failed.', [
            'generation_id' => $this->generationId,
            'exception' => $e === null ? null : $e::class,
            'reason' => $e?->getMessage(),
        ]);
    }

    /**
     * A final error, or a retryable one after the last attempt. An earlier attempt of an unknown
     * outcome may have created the generation, so the row stays pending whatever the last answer.
     */
    private function giveUp(Generation $generation, GenerationSync $sync, PixelforgeException $e): void
    {
        if ($generation->submit_outcome_unknown_at !== null || ! $e instanceof PixelforgeRequestFailed || ! self::createdNothing($e)) {
            Log::warning('The outcome of a generation submit is unknown; it stays pending for a resend with the same key.', [
                'generation_id' => $generation->id,
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return;
        }

        if ($e instanceof IdempotencyKeyReused) {
            Log::error('Pixelforge refused the idempotency key of a generation: the key was sent before with other params.', [
                'generation_id' => $generation->id,
                'error_code' => $e->errorCode,
            ]);
        }

        $sync->reject($generation, self::reason($e), $e->errorCode);
    }

    /**
     * Records the first create of the row that may have created the generation (ADR 0008).
     */
    private static function markOutcomeUnknown(Generation $generation): void
    {
        if ($generation->submit_outcome_unknown_at === null) {
            $generation->submit_outcome_unknown_at = now();
            $generation->save();
        }
    }

    /**
     * No answer, or an answer that does not prove that Pixelforge created nothing.
     */
    private static function outcomeUnknown(PixelforgeException $e): bool
    {
        return ! $e instanceof PixelforgeRequestFailed || ! self::createdNothing($e);
    }

    /**
     * Any 4xx, or a 503 overloaded, proves that Pixelforge created nothing (ADR 0008).
     */
    private static function createdNothing(PixelforgeRequestFailed $e): bool
    {
        return $e instanceof Overloaded || ($e->status >= 400 && $e->status < 500);
    }

    private static function reason(PixelforgeRequestFailed $e): string
    {
        return match (true) {
            $e instanceof ContentPolicyViolation => self::CONTENT_POLICY,
            $e instanceof ValidationFailed => $e->errorMessage ?? self::GENERIC,
            $e instanceof DailyLimitExceeded => self::DAILY_LIMIT,
            $e instanceof RateLimitExceeded, $e instanceof ConcurrencyLimitExceeded, $e instanceof Overloaded => self::BUSY,
            default => self::GENERIC,
        };
    }
}
