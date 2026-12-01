<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\FakeGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\Fake\AdvanceFakeGeneration;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => 'whsec_rate_limit_scenario',
        'services.pixelforge.fake.random_failures' => false,
        'services.pixelforge.fake.rate_per_minute' => 2,
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
});

/**
 * Runs each pushed job when it is due, the earliest first, with the clock moved to it, as a worker
 * would. A released SubmitGeneration runs again after its delay, with one more attempt.
 *
 * @return int The releases of a SubmitGeneration.
 */
function runQueueWithReleases(): int
{
    /** @var QueueFake $queue */
    $queue = Queue::getFacadeRoot();
    $seen = [];
    $due = [];
    $releases = 0;

    for ($step = 0; $step < 1000; $step++) {
        foreach ($queue->pushedJobs() as $pushed) {
            foreach ($pushed as ['job' => $job]) {
                if (isset($seen[spl_object_id($job)])) {
                    continue;
                }

                $seen[spl_object_id($job)] = true;
                $at = $job->delay instanceof DateTimeInterface ? CarbonImmutable::instance($job->delay) : now()->addSeconds((int) $job->delay);
                $due[] = [$at, $job, 1];
            }
        }

        if ($due === []) {
            return $releases;
        }

        usort($due, fn (array $a, array $b) => $a[0] <=> $b[0]);
        [$at, $job, $attempt] = array_shift($due);

        if ($at->greaterThan(now())) {
            Carbon::setTestNow($at);
        }

        if ($job instanceof SubmitGeneration) {
            $fake = new FakeJob;
            $fake->attempts = $attempt;
            $job->setJob($fake);
            app()->call($job->handle(...));
            $job->assertNotFailed();

            if ($fake->isReleased()) {
                $releases++;
                $due[] = [now()->toImmutable()->addSeconds((int) $fake->releaseDelay), $job, $attempt + 1];
            }
        } elseif ($job instanceof AdvanceFakeGeneration) {
            app()->call($job->handle(...));
        } else {
            throw new LogicException('An unexpected job was pushed: '.$job::class);
        }
    }

    throw new LogicException('The queue did not empty.');
}

test('5 quick submits at 2 requests a minute wait for the rate limit, then all succeed', function () {
    $log = Log::spy();
    $user = User::factory()->withCredits()->create();

    foreach (range(1, 5) as $n) {
        $this->actingAs($user)->post(route('generations.store'), [
            'prompt' => "A lighthouse on a cliff at dawn, take {$n}",
            'size' => '1024x1024',
            'quality' => 'low',
        ])->assertRedirect(route('history'));
    }

    $releases = runQueueWithReleases();

    $rows = Generation::query()->get();
    expect($rows)->toHaveCount(5)
        ->and($rows->pluck('status')->unique()->all())->toBe([GenerationStatus::Succeeded])
        ->and($rows->whereNotNull('rejected_at'))->toHaveCount(0)
        ->and(FakeGeneration::query()->count())->toBe(5)
        ->and($releases)->toBeGreaterThan(0)
        // 2 creates a minute: the 5th create is in the 3rd minute at the earliest.
        ->and(now()->greaterThanOrEqualTo(CarbonImmutable::parse('2026-12-01 10:02:00')))->toBeTrue();
    // A give-up of the retry policy rejects the row or logs a warning; neither happened.
    $log->shouldNotHaveReceived('warning');
    $log->shouldNotHaveReceived('error');
});
