<?php

namespace App\Pixelforge\Fake;

use Illuminate\Contracts\Cache\Repository;

/**
 * The requests-per-minute limit of the fake: one counter for the app, in a fixed UTC minute
 * window. The counter is an atomic increment in the cache store, so the web process, the queue
 * worker and the scheduler share it; nothing is counted in memory.
 */
final class FakeRateLimit
{
    private const KEY = 'fake-pixelforge:requests:';

    /** A window's counter outlives its minute, so a slow clock of another process still finds it. */
    private const TTL_SECONDS = 120;

    public function __construct(
        private readonly Repository $cache,
        private readonly int $perMinute,
    ) {}

    /**
     * Counts one call, also a call that then fails, and throws 429 rate_limit_exceeded when it is
     * past the limit of its minute, with Retry-After the whole seconds to the end of the window.
     */
    public function hit(string $method, string $path): void
    {
        $now = now()->utc();
        $key = self::KEY.$now->format('Y-m-d\TH:i');

        $this->cache->add($key, 0, self::TTL_SECONDS);
        $count = (int) $this->cache->increment($key);

        if ($count > $this->perMinute) {
            throw FakeErrors::rateLimitExceeded($method, $path, 60 - $now->second);
        }
    }
}
