<?php

namespace App\Pixelforge\Fake;

use App\Enums\Pixelforge\Fake\Keyword;
use App\Enums\Pixelforge\GenerationStatus;
use App\Models\FakeGeneration;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;
use LogicException;

/**
 * Moves a fake generation to its next status and sends the webhook of the change (ADR 0009). The
 * create dispatches the move to processing 1–3 s after it; that move dispatches the end,
 * succeeded or failed, 5–30 s after started_at, or 60–90 s with [slow], as the docs say. A row
 * that is not in the status just before the target is left as it is: a status never moves back.
 */
final class AdvanceFakeGeneration implements ShouldQueue
{
    use Queueable;

    /** With random failures on, 1 generation in 20 fails with internal_error. */
    private const RANDOM_FAILURE_ODDS = 20;

    /**
     * The draw of each delay in seconds, min and max included; null for random_int.
     *
     * @var (Closure(int, int): int)|null
     */
    private static ?Closure $drawSeconds = null;

    public function __construct(
        public readonly string $id,
        public readonly GenerationStatus $target,
    ) {}

    /** The first move of a generation the fake just stored. */
    public static function afterCreate(FakeGeneration $generation): void
    {
        self::dispatch($generation->id, GenerationStatus::Processing)
            ->delay($generation->created_at->addSeconds(self::drawSeconds(1, 3)));
    }

    /**
     * Draw each delay with the closure, as Lottery::fix() does for the odds; null draws at random again.
     *
     * @param  (Closure(int $min, int $max): int)|null  $draw
     */
    public static function drawSecondsUsing(?Closure $draw): void
    {
        self::$drawSeconds = $draw;
    }

    private static function drawSeconds(int $min, int $max): int
    {
        return (self::$drawSeconds ?? random_int(...))($min, $max);
    }

    public function handle(FakeWebhookSender $sender): void
    {
        $generation = DB::transaction(function (): ?FakeGeneration {
            $generation = FakeGeneration::query()->lockForUpdate()->find($this->id);

            if ($generation === null || $generation->status !== $this->prior()) {
                return null;
            }

            $this->apply($generation);
            $generation->save();

            return $generation;
        });

        if ($generation === null) {
            return;
        }

        // Send first, so the end never runs before it (only [reorder] reorders events). Dispatch the
        // end in a finally, so a send that throws does not leave the row in processing.
        if ($this->target === GenerationStatus::Processing) {
            try {
                $sender->send($generation, FakeWebhookSender::PROCESSING);
            } finally {
                $this->dispatchEnd($generation);
            }

            return;
        }

        if ($this->target === GenerationStatus::Failed) {
            $sender->send($generation, FakeWebhookSender::FAILED);

            return;
        }

        $sender->send($generation, FakeWebhookSender::SUCCEEDED);

        if ($generation->hasKeyword(Keyword::Reorder) && $generation->processing_event !== null) {
            $sender->resend($generation, $generation->processing_event);
        }
    }

    /** The one status from which the target can be reached; none for queued. */
    private function prior(): ?GenerationStatus
    {
        return match ($this->target) {
            GenerationStatus::Queued => null,
            GenerationStatus::Processing => GenerationStatus::Queued,
            GenerationStatus::Succeeded, GenerationStatus::Failed => GenerationStatus::Processing,
        };
    }

    private function apply(FakeGeneration $generation): void
    {
        $now = now()->utc()->startOfSecond();

        $generation->status = $this->target;

        match ($this->target) {
            GenerationStatus::Processing => $generation->started_at = $now,
            GenerationStatus::Succeeded => $generation->forceFill([
                'completed_at' => $now,
                // toApi() signs the image URL each time it is read, valid until this time.
                'image_url_expires_at' => $now->addDay(),
                'usage' => FakeUsageMaker::make($generation),
            ]),
            GenerationStatus::Failed => $generation->forceFill([
                'completed_at' => $now,
                'error' => $generation->hasKeyword(Keyword::Fail)
                    ? ['code' => 'generation_failed', 'message' => "The model couldn't produce an image for the prompt. You were not charged."]
                    : ['code' => 'internal_error', 'message' => 'Something went wrong on our side while generating. You were not charged; please retry.'],
            ]),
            GenerationStatus::Queued => null,
        };
    }

    private function dispatchEnd(FakeGeneration $generation): void
    {
        $seconds = $generation->hasKeyword(Keyword::Slow) ? self::drawSeconds(60, 90) : self::drawSeconds(5, 30);
        $startedAt = $generation->started_at ?? throw new LogicException('A processing generation has started_at.');

        self::dispatch($generation->id, self::fails($generation) ? GenerationStatus::Failed : GenerationStatus::Succeeded)
            ->delay($startedAt->addSeconds($seconds));
    }

    /** [fail] always fails; with random failures on, a generation with no [succeed] may fail. */
    private static function fails(FakeGeneration $generation): bool
    {
        if ($generation->hasKeyword(Keyword::Fail)) {
            return true;
        }

        return ! $generation->hasKeyword(Keyword::Succeed)
            && config()->boolean('services.pixelforge.fake.random_failures')
            && Lottery::odds(1, self::RANDOM_FAILURE_ODDS)->choose() === true;
    }
}
