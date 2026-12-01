<?php

use PHPUnit\Framework\AssertionFailedError;
use Tests\Feature\Queue\ThrowingJob;

// The worker catches the exception of a job and exits 0, so the exit code of queue:work does not
// show it.
test('workQueueAt fails when the job throws', function () {
    config(['queue.default' => 'database']);
    ThrowingJob::dispatch();

    expect(fn () => workQueueAt($this, now()))
        ->toThrow(AssertionFailedError::class, ThrowingJob::class.' threw RuntimeException: The job broke.');
});
