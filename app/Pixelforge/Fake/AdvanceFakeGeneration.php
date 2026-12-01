<?php

namespace App\Pixelforge\Fake;

use App\Pixelforge\GenerationStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;

/**
 * Moves a fake generation to its next status and sends the webhook of the change (ADR 0009). The
 * create dispatches the move to processing 1–3 s after it; that move dispatches the end,
 * succeeded or failed, 5–10 s after the create, or 60–90 s with [slow]. A row that is not in the
 * status just before the target is left as it is: a status never moves back.
 */
final class AdvanceFakeGeneration implements ShouldQueue
{
    use Queueable;

    /** With random failures on, 1 generation in 20 fails with internal_error. */
    private const RANDOM_FAILURE_ODDS = 20;

    public function __construct(
        public readonly string $id,
        public readonly GenerationStatus $target,
    ) {}

    /** The first move of a generation the fake just stored. */
    public static function afterCreate(FakeGeneration $generation): void
    {
        self::dispatch($generation->id, GenerationStatus::Processing)
            ->delay($generation->created_at->addSeconds(random_int(1, 3)));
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

        // The end is dispatched after the send, so it cannot run first on a sync queue or a second
        // worker (only [reorder] reorders events), and in a finally: a send that throws must not
        // leave the row processing, where a retry of this job does nothing and the row holds a
        // concurrency slot.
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
                'image_url' => url(FakePixelforge::PLACEHOLDER_IMAGE),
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
        $seconds = $generation->hasKeyword(Keyword::Slow) ? random_int(60, 90) : random_int(5, 10);

        self::dispatch($generation->id, self::fails($generation) ? GenerationStatus::Failed : GenerationStatus::Succeeded)
            ->delay($generation->created_at->addSeconds($seconds));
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
