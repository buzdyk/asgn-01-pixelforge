<?php

namespace App\Pixelforge;

use App\Exceptions\Pixelforge\PixelforgeException;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use Closure;
use InvalidArgumentException;

/**
 * Whether to send a failed Pixelforge call again, and after how many seconds (ADR 0012). The
 * delay backs off exponentially with a jitter that is never 0, and a Retry-After header is a
 * minimum under it.
 */
final class RetryPolicy
{
    /**
     * @var Closure(int, int): int
     */
    private readonly Closure $jitter;

    /**
     * @param  (Closure(int $min, int $max): int)|null  $jitter  Defaults to random_int.
     */
    public function __construct(
        private readonly int $maxAttempts = 5,
        private readonly int $baseSeconds = 5,
        private readonly int $capSeconds = 120,
        private readonly int $maxRetryAfterSeconds = 600,
        ?Closure $jitter = null,
    ) {
        foreach (compact('maxAttempts', 'baseSeconds', 'capSeconds', 'maxRetryAfterSeconds') as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("RetryPolicy {$name} must be 1 or more, got {$value}.");
            }
        }

        $this->jitter = $jitter ?? random_int(...);
    }

    /**
     * @param  int  $attempt  The tries made so far, the failed one included (the job's attempts()).
     * @return int|null Seconds to wait before the next try, or null to give up.
     */
    public function delay(PixelforgeException $e, int $attempt): ?int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException("RetryPolicy attempt must be 1 or more, got {$attempt}.");
        }

        if (! $e->retryable() || $attempt >= $this->maxAttempts) {
            return null;
        }

        $delay = $this->jittered($attempt);

        if ($e instanceof PixelforgeRequestFailed && $e->retryAfter !== null) {
            return max(min($e->retryAfter, $this->maxRetryAfterSeconds), $delay);
        }

        return $delay;
    }

    /**
     * A random wait from half the backoff (rounded up, so never 0) to the full backoff.
     */
    private function jittered(int $attempt): int
    {
        $backoff = $this->backoff($attempt);

        return ($this->jitter)(intdiv($backoff + 1, 2), $backoff);
    }

    /**
     * min(cap, base · 2^(attempt − 1)), with no overflow for a large attempt.
     */
    private function backoff(int $attempt): int
    {
        $backoff = $this->baseSeconds;

        for ($n = 1; $n < $attempt && $backoff < $this->capSeconds; $n++) {
            $backoff *= 2;
        }

        return min($this->capSeconds, $backoff);
    }
}
