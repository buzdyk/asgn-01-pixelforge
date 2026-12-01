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
        'services.pixelforge.webhook_secret' => 'whsec_slot_wait_scenario',
        'services.pixelforge.fake.random_failures' => false,
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
});

/**
 * Runs each pushed job when it is due, the earliest first, with the clock moved to it, as a worker
 * would. Each SubmitGeneration run must end with no release: only an error releases it.
 *
 * @return int The SubmitGeneration runs.
 */
function runQueueUntilEmpty(): int
{
    /** @var QueueFake $queue */
    $queue = Queue::getFacadeRoot();
    $seen = [];
    $due = [];
    $submits = 0;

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
            return $submits;
        }

        usort($due, fn (array $a, array $b) => $a[0] <=> $b[0]);
        [$at, $job] = array_shift($due);

        if ($at->greaterThan(now())) {
            Carbon::setTestNow($at);
        }

        if ($job instanceof SubmitGeneration) {
            $job->setJob(new FakeJob);
            app()->call($job->handle(...));
            $job->assertNotReleased();
            $job->assertNotFailed();
            $submits++;
        } elseif ($job instanceof AdvanceFakeGeneration) {
            app()->call($job->handle(...));
        } else {
            throw new LogicException('An unexpected job was pushed: '.$job::class);
        }
    }

    throw new LogicException('The queue did not empty.');
}

test('5 quick submits on the fake all reach Pixelforge: 2 wait for a slot, none is rejected', function () {
    $log = Log::spy();
    $user = User::factory()->withCredits()->create();

    foreach (range(1, 5) as $n) {
        $this->actingAs($user)->post(route('generations.store'), [
            'prompt' => "A lighthouse on a cliff at dawn, take {$n}",
            'size' => '1024x1024',
            'quality' => 'low',
        ])->assertRedirect(route('history'));
    }

    $submits = runQueueUntilEmpty();

    $rows = Generation::query()->get();
    expect($rows)->toHaveCount(5)
        ->and($rows->pluck('status')->unique()->all())->toBe([GenerationStatus::Succeeded])
        ->and($rows->whereNull('pixelforge_id'))->toHaveCount(0)
        ->and($rows->whereNotNull('rejected_at'))->toHaveCount(0)
        ->and($rows->whereNotNull('waiting_since'))->toHaveCount(2)
        ->and(FakeGeneration::query()->count())->toBe(5)
        ->and($submits)->toBeGreaterThan(5)
        ->and(now()->lessThan(CarbonImmutable::parse('2026-12-01 10:10:00')))->toBeTrue();
    // A give-up of the retry policy rejects the row or logs a warning; neither happened.
    $log->shouldNotHaveReceived('warning');
    $log->shouldNotHaveReceived('error');
});
