<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\Errors\RateLimitExceeded;
use App\Pixelforge\GenerationSync;
use App\Pixelforge\Pixelforge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The poll of ADR 0007, for webhooks that never came (ADR 0015). A queued or processing row with
 * no update for stale_seconds is fetched with GET /v1/generations/{id} and given to
 * GenerationSync::apply, as a webhook is. A pending row with no update for dead_pending_seconds
 * lost its submit job: it is sent again with the same key, which replays the same generation. A row
 * whose poll fails backs off, and after give_up_seconds of failures it leaves the slot gate (ADR 0016).
 */
class PollStuckGenerations extends Command
{
    protected $signature = 'pixelforge:poll';

    protected $description = 'Sync stuck Pixelforge generations and resend dead pending ones';

    public function handle(Pixelforge $pixelforge, GenerationSync $sync): int
    {
        $config = config()->array('services.pixelforge.poll');
        // RetryPolicy::delay is max(min(Retry-After, max_retry_after_seconds), jitter), and the
        // jitter reaches cap_seconds. A slot wait is max(min(Retry-After, max_retry_after_seconds),
        // jitter), and its jitter reaches SLOT_WAIT_JITTER_MAX_SECONDS. The longest release is the
        // largest of the three.
        $slotWaitJitterMax = SubmitGeneration::SLOT_WAIT_JITTER_MAX_SECONDS;
        $longestDelay = max(
            config()->integer('services.pixelforge.retry.max_retry_after_seconds'),
            config()->integer('services.pixelforge.retry.cap_seconds'),
            $slotWaitJitterMax,
        );

        foreach (['stale_seconds', 'dead_pending_seconds', 'batch', 'give_up_seconds', 'max_backoff_seconds'] as $key) {
            if (! is_int($config[$key] ?? null) || $config[$key] < 1) {
                $this->components->error("services.pixelforge.poll.{$key} must be 1 or more.");

                return self::FAILURE;
            }
        }

        if ($config['dead_pending_seconds'] <= $longestDelay) {
            $this->components->error("services.pixelforge.poll.dead_pending_seconds must be more than the largest of retry.max_retry_after_seconds, retry.cap_seconds and the {$slotWaitJitterMax} s top of a slot-wait jitter ({$longestDelay}).");

            return self::FAILURE;
        }

        $this->syncStale($pixelforge, $sync, $config);
        $this->resendDeadPending($config['dead_pending_seconds'], $config['batch']);

        return self::SUCCESS;
    }

    /**
     * A snapshot with no change writes nothing, so updated_at stays and the next run polls the
     * row again. A 429 rate_limit_exceeded stops the polls of this run. A row whose backoff is not
     * due is not selected, and the rows with no backoff sort first, so a row in backoff never takes
     * the place of a healthy stale row in the batch.
     *
     * @param  array<array-key, mixed>  $config  services.pixelforge.poll, checked
     */
    private function syncStale(Pixelforge $pixelforge, GenerationSync $sync, array $config): void
    {
        $rows = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', now()->subSeconds($config['stale_seconds']))
            ->where(fn ($query) => $query->whereNull('poll_next_at')->orWhere('poll_next_at', '<=', now()))
            ->orderByRaw('poll_failing_since is not null')
            ->orderBy('updated_at')
            ->limit($config['batch'])
            ->get(['id', 'pixelforge_id', 'poll_failing_since']);

        foreach ($rows as $row) {
            try {
                $sync->apply($pixelforge->getGeneration((string) $row->pixelforge_id));
            } catch (RateLimitExceeded $e) {
                Log::warning('The poll of stuck generations hit the rate limit; the other rows wait for the next run.', [
                    'generation_id' => $row->id,
                    'retry_after' => $e->retryAfter,
                ]);

                return;
            } catch (Throwable $e) {
                $this->backOff($row, $e, $config);

                continue;
            }

            if ($row->poll_failing_since !== null) {
                // The base query: a clear is no update of the row, so it leaves updated_at.
                Generation::query()->whereKey($row->id)->toBase()->update([
                    'poll_failing_since' => null,
                    'poll_next_at' => null,
                ]);
            }
        }
    }

    /**
     * The gap to the next poll is the time the row has been failing, between stale_seconds and
     * max_backoff_seconds, so it about doubles from one poll to the next. Status and updated_at
     * do not change: a generation that exists at Pixelforge must still be settled and charged.
     *
     * @param  array<array-key, mixed>  $config  services.pixelforge.poll, checked
     */
    private function backOff(Generation $row, Throwable $e, array $config): void
    {
        $failingSince = $row->poll_failing_since ?? now()->toImmutable();
        $failingFor = (int) $failingSince->diffInSeconds(now(), true);
        $gap = min(max($failingFor, $config['stale_seconds']), $config['max_backoff_seconds']);

        // A webhook may have settled the row since the select: a terminal row is left alone.
        Generation::query()
            ->whereKey($row->id)
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->toBase()
            ->update([
                'poll_failing_since' => $failingSince,
                'poll_next_at' => now()->addSeconds($gap),
            ]);

        if ($failingFor < $config['give_up_seconds']) {
            Log::warning('The poll of a stuck generation failed; the row backs off and is otherwise unchanged.', [
                'generation_id' => $row->id,
                'exception' => $e::class,
            ]);

            return;
        }

        Log::error('The poll of a stuck generation has failed past give_up_seconds; the row holds no local slot.', [
            'generation_id' => $row->id,
            'exception' => $e::class,
            'poll_failing_since' => $failingSince->toIso8601String(),
        ]);
    }

    /**
     * The touch is conditional, so a row that its job touched since the select is not sent twice,
     * and a second run in the same minute finds the row fresh.
     */
    private function resendDeadPending(int $deadSeconds, int $batch): void
    {
        $threshold = now()->subSeconds($deadSeconds);

        $ids = Generation::query()
            ->where('status', GenerationStatus::Pending)
            ->where('updated_at', '<', $threshold)
            ->orderBy('updated_at')
            ->limit($batch)
            ->pluck('id');

        foreach ($ids as $id) {
            $touched = Generation::query()
                ->whereKey($id)
                ->where('status', GenerationStatus::Pending)
                ->where('updated_at', '<', $threshold)
                ->update(['updated_at' => now()]);

            if ($touched === 0) {
                continue;
            }

            Log::info('A pending generation had no update past the limit; its submit is sent again with the same key.', [
                'generation_id' => $id,
            ]);

            SubmitGeneration::dispatch($id);
        }
    }
}
