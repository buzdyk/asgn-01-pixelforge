<?php

namespace Tests\Feature\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * A queued job that throws, for the tests of workQueueAt().
 */
class ThrowingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('The job broke.');
    }
}
