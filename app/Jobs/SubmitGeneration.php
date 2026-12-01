<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\IdempotencyKeyReused;
use App\Exceptions\Pixelforge\Errors\Overloaded;
use App\Exceptions\Pixelforge\PixelforgeException;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Models\Generation;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\FailureMessage;
use App\Pixelforge\GenerationSync;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\RetryPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Sends a pending generation to Pixelforge, with its id as the Idempotency-Key and
 * metadata.local_id, so a retry or a resend replays the same generation (ADR 0007). A retryable
 * error releases the job with the delay of the RetryPolicy (ADR 0012). Each release and each slot
 * wait touches the row first, so the poll does not resend a row whose job waits (ADR 0015). The
 * row becomes rejected only when no create of it had an unknown outcome and the last answer
 * proves Pixelforge created nothing (ADR 0008): after an unknown outcome it stays pending, for a
 * resend with the same key.
 *
 * The row records each create in flight: create_sent_at is set before the call and cleared after
 * its answer. A job that finds it set knows that a worker died during an earlier create, which is
 * an unknown outcome (ADR 0008): the answer to the retry may be a 401, a 429 or a 503 checked
 * before the replay, so it proves nothing.
 *
 * A full slot limit of the account is a wait, not an error (ADR 0014): our own in-flight rows and
 * the waits ahead of this one at the limit (the local gate), or a 429 concurrency_limit_exceeded.
 * The row stays pending, and a fresh job with the error attempts so far tries again, so a slot
 * wait uses none of the error budget. After max_seconds of waiting the row is rejected as busy,
 * unless a create of it had an unknown outcome.
 */
final class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** The error code of a row that waited too long for a free slot. */
    public const SLOT_WAIT_CODE = 'concurrency_limit_exceeded';

    /** The top of the jitter of a slot wait, in seconds: the floor of its delay is random up to it. */
    public const SLOT_WAIT_JITTER_MAX_SECONDS = 10;

    /**
     * Any exception fails the job at once: only the RetryPolicy decides on a retry, by release().
     */
    public int $maxExceptions = 1;

    /**
     * @param  int  $priorErrorAttempts  The error attempts of the jobs before the last slot wait.
     */
    public function __construct(
        public readonly string $generationId,
        public readonly int $priorErrorAttempts = 0,
    ) {}

    /**
     * As many tries as the RetryPolicy allows, so the queue never stops the job before the policy.
     * A slot wait starts a fresh job, so it uses no try.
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

        if ($generation->create_sent_at !== null) {
            // An earlier create got no recorded answer: it may have created the generation.
            self::recordAnswer($generation, outcomeUnknown: true);
        }

        $params = new CreateGenerationParams(
            prompt: $generation->prompt,
            size: $generation->size,
            quality: $generation->quality,
            referenceImages: $generation->reference_images,
            metadata: ['local_id' => $generation->id],
        );

        if (self::slotsFull($generation)) {
            $this->waitForSlot($generation, $sync, null);

            return;
        }

        $generation->create_sent_at = now();
        $generation->save();

        try {
            $snapshot = $pixelforge->createGeneration($params, $generation->id);
        } catch (UnexpectedValueException $e) {
            // A 2xx that does not map: Pixelforge created the generation.
            self::recordAnswer($generation, outcomeUnknown: true);

            throw $e;
        } catch (ConcurrencyLimitExceeded $e) {
            self::recordAnswer($generation, outcomeUnknown: false);
            $this->waitForSlot($generation, $sync, $e->retryAfter);

            return;
        } catch (PixelforgeException $e) {
            self::recordAnswer($generation, self::outcomeUnknown($e));

            $delay = $policy->delay($e, $this->priorErrorAttempts + $this->attempts());

            if ($delay !== null) {
                // Every release touches the row, so the poll does not take a waiting row for dead.
                $generation->touch();
                $this->release($delay);
            } else {
                $this->giveUp($generation, $sync, $e);
            }

            return;
        }

        try {
            $sync->apply($snapshot);
        } catch (Throwable $e) {
            // A 2xx that the app cannot apply to the row (no known row, a refused rate, a deadlock):
            // Pixelforge created the generation.
            self::recordAnswer($generation, outcomeUnknown: true);

            throw $e;
        }

        // Cleared only now: a worker that dies before the 2xx is applied leaves the marker set.
        self::recordAnswer($generation, outcomeUnknown: false);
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
     * Our own rows that hold a slot of the account, and the rows that wait ahead of this one, are
     * at the limit: a create would get a 429 and spend a request of the shared rate limit. A row
     * waits ahead when its wait started first (the id breaks a tie) and is still in its time limit,
     * so a freed slot goes to the oldest wait, not to the newest submit. A row whose poll has failed
     * for give_up_seconds holds no local slot (ADR 0016): the 429 of Pixelforge stays the authority.
     */
    private static function slotsFull(Generation $generation): bool
    {
        $givenUp = now()->subSeconds(config()->integer('services.pixelforge.poll.give_up_seconds'));

        $inFlight = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->where(fn ($query) => $query->whereNull('poll_failing_since')->orWhere('poll_failing_since', '>', $givenUp))
            ->count();

        $waitingAhead = Generation::query()
            ->where('status', GenerationStatus::Pending)
            ->whereKeyNot($generation->id)
            ->where('waiting_since', '>', now()->subSeconds(config()->integer('services.pixelforge.slot_wait.max_seconds')))
            ->when($generation->waiting_since !== null, fn ($query) => $query->where(
                fn ($query) => $query->where('waiting_since', '<', $generation->waiting_since)
                    ->orWhere(fn ($query) => $query->where('waiting_since', $generation->waiting_since)->where('id', '<', $generation->id)),
            ))
            ->count();

        return $inFlight + $waitingAhead >= config()->integer('services.pixelforge.slot_wait.limit');
    }

    /**
     * Tries again in a fresh job that carries the error attempts so far, or ends the wait after
     * max_seconds since its start. The sync queue ignores a delay, so there the fresh job would run
     * at once inside this one: the job is released, which ends it with no retry.
     */
    private function waitForSlot(Generation $generation, GenerationSync $sync, ?int $retryAfter): void
    {
        $maxSeconds = config()->integer('services.pixelforge.slot_wait.max_seconds');

        if ($generation->waiting_since !== null && $generation->waiting_since->addSeconds($maxSeconds)->lessThanOrEqualTo(now())) {
            $this->endSlotWait($generation, $sync);

            return;
        }

        $generation->waiting_since ??= now();
        $generation->touch();

        $maxRetryAfter = config()->integer('services.pixelforge.retry.max_retry_after_seconds');
        $delay = max(min($retryAfter ?? 5, $maxRetryAfter), random_int(5, self::SLOT_WAIT_JITTER_MAX_SECONDS));

        if ($this->job instanceof SyncJob) {
            $this->release($delay);

            return;
        }

        // This try was a slot wait, not an error.
        self::dispatch($generation->id, $this->priorErrorAttempts + $this->attempts() - 1)
            ->onConnection($this->connection)
            ->onQueue($this->queue)
            ->delay($delay);
    }

    /**
     * A slot wait created nothing at Pixelforge, but an earlier create of an unknown outcome may
     * have created the generation (ADR 0008).
     */
    private function endSlotWait(Generation $generation, GenerationSync $sync): void
    {
        if ($generation->submit_outcome_unknown_at !== null) {
            Log::warning('A generation waited for a free slot past the limit after a create of unknown outcome; it stays pending for a resend with the same key.', [
                'generation_id' => $generation->id,
                'waiting_since' => $generation->waiting_since?->toIso8601ZuluString(),
            ]);

            return;
        }

        $sync->reject($generation, FailureMessage::rejected(self::SLOT_WAIT_CODE), self::SLOT_WAIT_CODE);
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

        // The user reads the message of the code when the row is read; ours is stored as a record (ADR 0018).
        $sync->reject($generation, FailureMessage::rejected($e->errorCode, $e->errorMessage), $e->errorCode);
    }

    /**
     * Clears the create in flight, and records the first create of the row that may have created
     * the generation (ADR 0008), in one save, so no crash between the two loses the unknown outcome.
     */
    private static function recordAnswer(Generation $generation, bool $outcomeUnknown): void
    {
        $generation->create_sent_at = null;

        if ($outcomeUnknown) {
            $generation->submit_outcome_unknown_at ??= now();
        }

        $generation->save();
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
}
