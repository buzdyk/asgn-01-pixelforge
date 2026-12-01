<?php

namespace Tests\Feature\Pixelforge\Fake;

use App\Jobs\SubmitGeneration;
use App\Pixelforge\Fake\AdvanceFakeGeneration;
use App\Pixelforge\Fake\RetryFakeWebhook;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use LogicException;

/**
 * Runs the jobs that Queue::fake() caught, as a worker would: each when it is due, the earliest
 * first, with the clock moved to it, until no job is left.
 */
final class FakeQueue
{
    public static function runUntilEmpty(): void
    {
        /** @var QueueFake $queue */
        $queue = Queue::getFacadeRoot();
        $seen = [];
        $due = [];

        for ($step = 0; $step < 1000; $step++) {
            foreach ($queue->pushedJobs() as $pushed) {
                foreach ($pushed as ['job' => $job]) {
                    if (isset($seen[spl_object_id($job)])) {
                        continue;
                    }

                    $seen[spl_object_id($job)] = true;
                    $at = $job->delay instanceof DateTimeInterface ? CarbonImmutable::instance($job->delay) : now()->addSeconds((int) $job->delay);
                    $due[] = [$at, $job];
                }
            }

            if ($due === []) {
                return;
            }

            usort($due, fn (array $a, array $b) => $a[0] <=> $b[0]);
            [$at, $job] = array_shift($due);

            if ($at->greaterThan(now())) {
                Carbon::setTestNow($at);
            }

            if ($job instanceof SubmitGeneration) {
                $job->setJob(new FakeJob);
                app()->call($job->handle(...));
                $job->assertNotFailed();
            } elseif ($job instanceof AdvanceFakeGeneration || $job instanceof RetryFakeWebhook) {
                app()->call($job->handle(...));
            } else {
                throw new LogicException('An unexpected job was pushed: '.$job::class);
            }
        }

        throw new LogicException('The queue did not empty.');
    }
}
