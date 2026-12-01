<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Charge;
use App\Models\Generation;
use App\Pixelforge\Errors\NotFound;
use App\Pixelforge\Errors\Overloaded;
use App\Pixelforge\PixelforgeUnreachable;
use App\Pixelforge\RetryPolicy;
use App\Pixelforge\UnknownGeneration;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const POLL_BASE = 'https://pixelforge.test/v1';

const POLL_SECRET = 'whsec_poll_stuck_generations';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => POLL_BASE,
        'services.pixelforge.api_key' => 'pf_test_7c2e9a4b1d6f3e8a',
        'services.pixelforge.webhook_secret' => POLL_SECRET,
    ]);

    $this->travelTo('2026-12-01 10:00:00');
});

/**
 * A row of the given status whose last update was $age seconds ago.
 *
 * @param  string  $state  a state of the generation factory
 */
function pollRow(string $state, int $age): Generation
{
    $factory = Generation::factory();
    $factory = match ($state) {
        'pending' => $factory->pending(),
        'queued' => $factory->queued(),
        'processing' => $factory->processing(),
        'succeeded' => $factory->succeeded(),
        'failed' => $factory->failed(),
        'rejected' => $factory->rejected(),
        default => throw new InvalidArgumentException("No generation factory state {$state}."),
    };

    return $factory->create(['updated_at' => now()->subSeconds($age)]);
}

/**
 * The Pixelforge generation of the row, as GET /v1/generations/{id} answers it.
 *
 * @param  string  $status  queued, processing, succeeded or failed
 * @param  array<string, mixed>  $overrides  top-level fields of the generation object
 * @return array<string, mixed>
 */
function pollSnapshot(Generation $generation, string $status, array $overrides = []): array
{
    $data = match ($status) {
        'queued' => pixelforgeFixture('generation-queued'),
        'processing' => array_replace(pixelforgeFixture('generation-queued'), ['status' => 'processing', 'started_at' => '2026-11-04T14:03:13Z']),
        'succeeded' => pixelforgeFixture('generation-succeeded'),
        'failed' => pixelforgeFixture('generation-failed'),
        default => throw new InvalidArgumentException("Pixelforge has no generation status {$status}."),
    };
    $data['id'] = $generation->pixelforge_id;
    $data['metadata'] = ['local_id' => $generation->id];

    return array_replace($data, $overrides);
}

function pollUrl(Generation $generation): string
{
    return POLL_BASE.'/generations/'.$generation->pixelforge_id;
}

/**
 * Each GET of the run answers the row's own status: a snapshot with no change.
 */
function fakeUnchangedPolls(): void
{
    Http::fake([POLL_BASE.'/generations/*' => function (Request $request) {
        $generation = Generation::query()->where('pixelforge_id', basename($request->url()))->sole();

        return Http::response(pollSnapshot($generation, $generation->status->value));
    }]);
}

/**
 * The Pixelforge ids of the GETs of the run, in order.
 *
 * @return list<string>
 */
function polledIds(): array
{
    return array_values(Http::recorded()->map(fn (array $pair) => basename($pair[0]->url()))->all());
}

function runPoll(): int
{
    return Artisan::call('pixelforge:poll');
}

function expectUnchanged(Generation $generation): void
{
    $row = $generation->fresh();

    expect($row?->status)->toBe($generation->status)
        ->and($row?->updated_at?->toDateTimeString())->toBe($generation->updated_at?->toDateTimeString())
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe(0);
}

test('the schedule runs the poll every minute, on one server, with no overlap for at most 5 minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'pixelforge:poll'));

    expect($events)->toHaveCount(1);

    $event = $events->sole();
    expect($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        // A run killed mid-way keeps its lock until it expires: 5 minutes, not the default day.
        ->and($event->expiresAt)->toBe(5)
        ->and($event->onOneServer)->toBeTrue();
});

test('a stale row is fetched and applied', function (string $state, string $status, GenerationStatus $to, int $charges) {
    $generation = pollRow($state, 61);
    Http::fake([pollUrl($generation) => Http::response(pollSnapshot($generation, $status))]);

    expect(runPoll())->toBe(0);

    Http::assertSentCount(1);
    expect($generation->fresh()?->status)->toBe($to)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe($charges);
})->with([
    'queued to processing' => ['queued', 'processing', GenerationStatus::Processing, 0],
    'queued to succeeded' => ['queued', 'succeeded', GenerationStatus::Succeeded, 1],
    'processing to succeeded' => ['processing', 'succeeded', GenerationStatus::Succeeded, 1],
    'processing to failed' => ['processing', 'failed', GenerationStatus::Failed, 0],
]);

test('the oldest stale row goes first, and a run sends at most batch GETs', function () {
    config(['services.pixelforge.poll.batch' => 2]);
    $middle = pollRow('processing', 200);
    $newest = pollRow('queued', 100);
    $oldest = pollRow('queued', 300);
    fakeUnchangedPolls();

    runPoll();

    expect(polledIds())->toBe([$oldest->pixelforge_id, $middle->pixelforge_id]);
    expectUnchanged($newest);
});

test('25 stale rows get at most batch GETs in one run', function () {
    foreach (range(1, 25) as $n) {
        pollRow($n % 2 === 0 ? 'queued' : 'processing', 60 + $n);
    }
    fakeUnchangedPolls();

    runPoll();

    Http::assertSentCount(10);
});

test('a snapshot with no change writes nothing, and the next run polls the row again', function (string $state) {
    $generation = pollRow($state, 61);
    fakeUnchangedPolls();

    runPoll();

    Http::assertSentCount(1);
    expectUnchanged($generation);

    $this->travel(60)->seconds();
    runPoll();

    Http::assertSentCount(2);
    expectUnchanged($generation);
})->with(['queued', 'processing']);

test('a row fresher than stale_seconds is not polled', function (string $state, int $age) {
    pollRow($state, $age);
    fakeUnchangedPolls();

    runPoll();

    Http::assertNothingSent();
})->with([
    'queued 30 s' => ['queued', 30],
    'processing 59 s' => ['processing', 59],
    'queued at the limit' => ['queued', 60],
]);

test('stale_seconds comes from the config', function () {
    config(['services.pixelforge.poll.stale_seconds' => 120]);
    pollRow('queued', 100);
    $stale = pollRow('queued', 121);
    fakeUnchangedPolls();

    runPoll();

    expect(polledIds())->toBe([$stale->pixelforge_id]);
});

test('a 429 rate_limit_exceeded stops the run and the other rows wait', function () {
    $first = pollRow('queued', 300);
    $second = pollRow('processing', 200);
    Http::fake([
        pollUrl($first) => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429, ['Retry-After' => '20']),
        pollUrl($second) => Http::response(pollSnapshot($second, 'succeeded')),
    ]);

    runPoll();

    expect(polledIds())->toBe([$first->pixelforge_id]);
    expectUnchanged($first);
    expectUnchanged($second);
});

test('any other error is logged as a warning and the run goes on to the next row', function (Closure $answer, string $exception) {
    $log = Log::spy();
    $broken = pollRow('queued', 300);
    $next = pollRow('processing', 200);
    Http::fake([
        pollUrl($broken) => $answer($broken),
        pollUrl($next) => Http::response(pollSnapshot($next, 'succeeded')),
    ]);

    expect(runPoll())->toBe(0);

    expectUnchanged($broken);
    expect($next->fresh()?->status)->toBe(GenerationStatus::Succeeded);
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => $context === ['generation_id' => $broken->id, 'exception' => $exception],
    );
})->with([
    '404 not_found' => [fn () => Http::response(pixelforgeFixture('error-not-found'), 404), NotFound::class],
    '503 overloaded' => [fn () => Http::response(pixelforgeFixture('error-overloaded'), 503), Overloaded::class],
    'a timeout' => [fn () => Http::failedConnection('cURL error 28: Operation timed out'), PixelforgeUnreachable::class],
    'an unknown generation' => [
        fn (Generation $generation) => Http::response(pollSnapshot($generation, 'succeeded', ['metadata' => ['local_id' => '0193a1b2-0000-7000-8000-000000000000']])),
        UnknownGeneration::class,
    ],
    'a succeeded snapshot with no usage' => [
        fn (Generation $generation) => Http::response(pollSnapshot($generation, 'succeeded', ['usage' => null])),
        InvalidArgumentException::class,
    ],
    'a body that does not map' => [fn () => Http::response(['object' => 'generation']), UnexpectedValueException::class],
]);

test('a dead pending row is touched and sent again with the same id, and logged at info', function () {
    Queue::fake();
    $log = Log::spy();
    $generation = pollRow('pending', 661);

    runPoll();

    Http::assertNothingSent();
    Queue::assertPushed(SubmitGeneration::class, 1);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id && $job->priorErrorAttempts === 0);

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Pending)
        ->and($row?->updated_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
    $log->shouldHaveReceived('info')->once()->withArgs(
        fn (string $message, array $context) => $context === ['generation_id' => $generation->id],
    );
});

test('a pending row whose job waits in a release is not resent; a dead one is resent once', function () {
    Queue::fake();
    // 300 s old, its job queued with a release of up to 600 s.
    $waiting = pollRow('pending', 300);
    SubmitGeneration::dispatch($waiting->id)->delay(600);
    $dead = pollRow('pending', 661);

    runPoll();
    $this->travel(30)->seconds();
    runPoll();

    expect(Queue::pushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $waiting->id))->toHaveCount(1)
        ->and(Queue::pushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $dead->id))->toHaveCount(1)
        ->and(Queue::pushed(SubmitGeneration::class))->toHaveCount(2);
});

test('dead_pending_seconds comes from the config', function () {
    Queue::fake();
    config([
        'services.pixelforge.retry.max_retry_after_seconds' => 100,
        'services.pixelforge.retry.cap_seconds' => 100,
        'services.pixelforge.poll.dead_pending_seconds' => 120,
    ]);
    pollRow('pending', 100);
    $dead = pollRow('pending', 121);

    expect(runPoll())->toBe(0);

    Queue::assertPushed(SubmitGeneration::class, 1);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $dead->id);
});

test('a run resends at most batch dead rows, the oldest first', function () {
    Queue::fake();
    config(['services.pixelforge.poll.batch' => 2]);
    $middle = pollRow('pending', 800);
    pollRow('pending', 700);
    $oldest = pollRow('pending', 900);

    runPoll();

    $sent = Queue::pushed(SubmitGeneration::class)->map(fn (SubmitGeneration $job) => $job->generationId)->all();
    expect($sent)->toBe([$oldest->id, $middle->id]);
});

test('a terminal row is never selected', function (string $state) {
    Queue::fake();
    $generation = pollRow($state, 3600);
    fakeUnchangedPolls();

    runPoll();

    Http::assertNothingSent();
    Queue::assertNothingPushed();
    expect($generation->fresh()?->updated_at?->toDateTimeString())->toBe($generation->updated_at?->toDateTimeString());
})->with(['succeeded', 'failed', 'rejected']);

test('the submit job touches the row before each release', function (Closure $arrange) {
    Queue::fake();
    app()->instance(RetryPolicy::class, new RetryPolicy(jitter: fn (int $min, int $max): int => $max));
    $generation = pollRow('pending', 20);
    $arrange();

    $fake = new FakeJob;
    $job = (new SubmitGeneration($generation->id))->setJob($fake);
    app()->call([$job, 'handle']);

    expect($job->job?->isReleased() || Queue::pushed(SubmitGeneration::class)->isNotEmpty())->toBeTrue()
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Pending)
        ->and($generation->fresh()?->updated_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
})->with([
    'an error retry' => [fn () => Http::fake([POLL_BASE.'/generations' => Http::response(pixelforgeFixture('error-overloaded'), 503)])],
    'a 429 slot wait' => [fn () => Http::fake([POLL_BASE.'/generations' => Http::response(pixelforgeFixture('error-concurrency-limit-exceeded'), 429)])],
    'a local slot wait' => [fn () => Generation::factory()->count(3)->processing()->create()],
]);

test('a poll and a late webhook charge the generation once and never move it back', function () {
    $generation = pollRow('processing', 61);
    Http::fake([pollUrl($generation) => Http::response(pollSnapshot($generation, 'succeeded'))]);

    runPoll();
    $charge = Charge::query()->where('generation_id', $generation->id)->sole()->getAttributes();

    foreach (['evt_poll_1' => 'succeeded', 'evt_poll_2' => 'processing'] as $eventId => $status) {
        $body = json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'generation.'.$status,
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => pollSnapshot($generation, $status)],
        ], JSON_THROW_ON_ERROR);

        postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, POLL_SECRET)])->assertOk();
    }

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and(Charge::query()->where('generation_id', $generation->id)->sole()->getAttributes())->toBe($charge);
});

test('a bad poll config is refused, and the run sends nothing', function (array $settings) {
    Queue::fake();
    config(collect($settings)->mapWithKeys(fn (int $value, string $key) => ["services.pixelforge.{$key}" => $value])->all());
    pollRow('queued', 3600);
    pollRow('pending', 3600);
    fakeUnchangedPolls();

    expect(runPoll())->toBe(1);

    Http::assertNothingSent();
    Queue::assertNothingPushed();
})->with([
    'stale_seconds 0' => [['poll.stale_seconds' => 0]],
    'dead_pending_seconds -1' => [['poll.dead_pending_seconds' => -1]],
    'batch 0' => [['poll.batch' => 0]],
    'dead_pending_seconds at max_retry_after_seconds' => [['poll.dead_pending_seconds' => 600]],
    'dead_pending_seconds under max_retry_after_seconds' => [['poll.dead_pending_seconds' => 300]],
    // The jitter of a release reaches cap_seconds, so 700 is over the default 660.
    'dead_pending_seconds under cap_seconds' => [['retry.cap_seconds' => 700]],
    // The jitter of a slot wait reaches 10 s, whatever the retry settings.
    'dead_pending_seconds at the slot-wait jitter top' => [[
        'retry.max_retry_after_seconds' => 5,
        'retry.cap_seconds' => 5,
        'poll.dead_pending_seconds' => 10,
    ]],
]);
