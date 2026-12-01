<?php

use App\Enums\GenerationStatus;
use App\Exceptions\Pixelforge\PixelforgeNotConfigured;
use App\Exceptions\Pixelforge\UnknownGeneration;
use App\Exceptions\Pricing\InvalidRateException;
use App\Jobs\SubmitGeneration;
use App\Models\Charge;
use App\Models\Generation;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\FailureMessage;
use App\Pixelforge\GenerationSync;
use App\Pixelforge\RetryPolicy;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const SUBMIT_URL = 'https://pixelforge.test/v1/generations';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_1e4c7a2b9d5f8e3a',
    ]);

    // The jitter takes the top of its range less 1, so each delay is known: 4 s on the 1st
    // attempt (backoff 5), 9 s on the 2nd (backoff 10).
    app()->instance(RetryPolicy::class, new RetryPolicy(jitter: fn (int $min, int $max): int => $max - 1));

    $this->travelTo('2026-12-01 10:00:00');
});

/**
 * Runs the job on a fake queue job of the given attempt, and returns it for the assertions.
 */
function runSubmit(Generation $generation, int $attempt = 1, int $priorErrorAttempts = 0): SubmitGeneration
{
    $fake = new FakeJob;
    $fake->attempts = $attempt;
    $job = (new SubmitGeneration($generation->id, $priorErrorAttempts))->setJob($fake);

    app()->call([$job, 'handle']);

    return $job;
}

/**
 * A 202 of POST /generations: a generation fixture with the local_id of the row.
 *
 * @param  array<string, string>  $headers
 */
function fakeCreate(Generation $generation, string $fixture = 'generation-queued', array $headers = []): void
{
    $body = pixelforgeFixture($fixture);
    $body['metadata'] = ['local_id' => $generation->id];

    Http::fake([SUBMIT_URL => Http::response($body, 202, $headers)]);
}

/**
 * @param  array<string, string>  $headers
 */
function fakeCreateError(string $fixture, int $status, array $headers = []): void
{
    Http::fake([SUBMIT_URL => Http::response(pixelforgeFixture($fixture), $status, $headers)]);
}

function fakeCreateTimeout(): void
{
    Http::fake([SUBMIT_URL => Http::failedConnection('cURL error 28: Operation timed out')]);
}

function expectStillPending(Generation $generation): void
{
    $row = $generation->fresh();

    expect($row?->status)->toBe(GenerationStatus::Pending)
        ->and($row?->rejected_at)->toBeNull()
        ->and($row?->pixelforge_id)->toBeNull()
        ->and(Charge::query()->count())->toBe(0);
}

function expectRejected(Generation $generation, string $message, ?string $code): void
{
    $row = $generation->fresh();

    expect($row?->status)->toBe(GenerationStatus::Rejected)
        ->and($row?->rejected_at?->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($row?->error_message)->toBe($message)
        ->and($row?->error_code)->toBe($code)
        ->and($row?->pixelforge_id)->toBeNull()
        ->and(Charge::query()->count())->toBe(0);
}

/**
 * The retryable errors of a create, by a fake of each.
 *
 * @return array<string, array{Closure(): void}>
 */
function retryableCreateErrors(): array
{
    return [
        'rate_limit_exceeded' => [fn () => fakeCreateError('error-rate-limit-exceeded', 429)],
        'overloaded' => [fn () => fakeCreateError('error-overloaded', 503)],
        'an unknown 502' => [fn () => fakeCreateError('error-unknown-code', 502)],
        'a timeout' => [fn () => fakeCreateTimeout()],
    ];
}

test('the job allows as many tries as the retry policy', function () {
    config(['services.pixelforge.retry.max_attempts' => 7]);

    expect((new SubmitGeneration('id'))->tries())->toBe(7);
});

test('a row that is not pending is not sent', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();
    $before = $generation->fresh()?->getAttributes();
    Http::fake();

    $job = runSubmit($generation);

    Http::assertNothingSent();
    $job->assertNotReleased();
    $job->assertNotFailed();
    expect($generation->fresh()?->getAttributes())->toBe($before);
})->with(['queued', 'processing', 'succeeded', 'failed', 'rejected']);

test('a row that no longer exists is not sent', function () {
    $generation = Generation::factory()->create();
    $generation->delete();
    Http::fake();

    runSubmit($generation)->assertNotReleased();

    Http::assertNothingSent();
});

test('a 202 stores the pixelforge_id and moves the row forward', function () {
    $generation = Generation::factory()->create([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'reference_images' => ['https://example.com/style.png'],
    ]);
    fakeCreate($generation);

    $job = runSubmit($generation);

    $job->assertNotReleased();
    $job->assertNotFailed();
    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Queued)
        ->and($row?->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and(Charge::query()->count())->toBe(0);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === SUBMIT_URL
        && $request->header('Idempotency-Key') === [$generation->id]
        && json_decode($request->body(), true) === [
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => $generation->size->value,
            'quality' => $generation->quality->value,
            'reference_images' => ['https://example.com/style.png'],
            'metadata' => ['local_id' => $generation->id],
        ]);
    Http::assertSentCount(1);
});

test('a replayed 202 of any status is applied', function (string $fixture, GenerationStatus $status) {
    $generation = Generation::factory()->create();
    fakeCreate($generation, $fixture, ['Idempotent-Replayed' => 'true']);

    runSubmit($generation)->assertNotReleased();

    expect($generation->fresh()?->status)->toBe($status)
        ->and($generation->fresh()?->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
})->with([
    'queued' => ['generation-queued', GenerationStatus::Queued],
    'succeeded' => ['generation-succeeded', GenerationStatus::Succeeded],
    'failed' => ['generation-failed', GenerationStatus::Failed],
]);

test('a replayed succeeded 202 charges once, also when it comes again', function () {
    $generation = Generation::factory()->create();
    fakeCreate($generation, 'generation-succeeded', ['Idempotent-Replayed' => 'true']);

    runSubmit($generation);
    runSubmit($generation, attempt: 2);
    app(GenerationSync::class)->apply(
        Snapshot::fromArray(array_replace(pixelforgeFixture('generation-succeeded'), ['metadata' => ['local_id' => $generation->id]]), true),
    );

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Succeeded)
        ->and(Charge::query()->count())->toBe(1)
        ->and(Charge::query()->sole()->generation_id)->toBe($generation->id)
        ->and($row?->user_charge?->nanos())->toBeGreaterThan(0);
    Http::assertSentCount(1);
});

test('a resend of the same row after a timeout sends the same key and creates one generation', function () {
    $generation = Generation::factory()->create();
    $body = pixelforgeFixture('generation-queued');
    $body['metadata'] = ['local_id' => $generation->id];
    Http::fake([SUBMIT_URL => Http::sequence()
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push($body, 202, ['Idempotent-Replayed' => 'true'])]);

    runSubmit($generation)->assertReleased(4);
    expectStillPending($generation);

    runSubmit($generation, attempt: 2)->assertNotReleased();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
    $keys = Http::recorded()->map(fn (array $pair) => $pair[0]->header('Idempotency-Key'))->all();
    expect($keys)->toBe([[$generation->id], [$generation->id]]);
    expect(Http::recorded()->map(fn (array $pair) => json_decode($pair[0]->body(), true)['metadata'])->all())
        ->toBe([['local_id' => $generation->id], ['local_id' => $generation->id]]);
});

test('a final error rejects the row with its message and keeps the code', function (string $fixture, int $status, string $message, string $code) {
    $generation = Generation::factory()->create();
    fakeCreateError($fixture, $status);

    $job = runSubmit($generation);

    $job->assertNotReleased();
    $job->assertNotFailed();
    expectRejected($generation, $message, $code);
    Http::assertSentCount(1);
})->with([
    'content_policy_violation' => ['error-content-policy-violation', 400, FailureMessage::CONTENT_POLICY, 'content_policy_violation'],
    'validation_failed' => ['error-validation-failed', 422, 'The selected size is invalid.', 'validation_failed'],
    'daily_limit_exceeded' => ['error-daily-limit-exceeded', 429, FailureMessage::DAILY_LIMIT, 'daily_limit_exceeded'],
    'invalid_api_key' => ['error-invalid-api-key', 401, FailureMessage::GENERIC, 'invalid_api_key'],
    'not_found' => ['error-not-found', 404, FailureMessage::GENERIC, 'not_found'],
    'an unknown 4xx code' => ['error-unknown-code', 400, FailureMessage::GENERIC, 'some_future_code'],
]);

test('a daily limit is rejected at once, with no delay until midnight', function () {
    $generation = Generation::factory()->create();
    fakeCreateError('error-daily-limit-exceeded', 429, ['Retry-After' => '50400']);

    runSubmit($generation)->assertNotReleased();

    expectRejected($generation, FailureMessage::DAILY_LIMIT, 'daily_limit_exceeded');
});

test('a reused idempotency key rejects the row and logs an error with the generation id', function () {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    fakeCreateError('error-idempotency-key-reused', 409);

    runSubmit($generation)->assertNotReleased();

    expectRejected($generation, FailureMessage::GENERIC, 'idempotency_key_reused');
    $log->shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
});

test('an invalid API key rejects the row with the generic message and logs one error with no key', function () {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    fakeCreateError('error-invalid-api-key', 401);

    runSubmit($generation)->assertNotReleased();

    expectRejected($generation, FailureMessage::GENERIC, 'invalid_api_key');
    $log->shouldHaveReceived('error')->once();
    $log->shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'API key'));

    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        $log->shouldNotHaveReceived(
            $level,
            fn (mixed ...$args) => str_contains((string) json_encode($args), 'pf_test_1e4c7a2b9d5f8e3a'),
        );
    }
});

test('a retryable error releases the job with the delay of the policy and the row stays pending', function (Closure $fake) {
    $generation = Generation::factory()->create();
    $fake();

    $job = runSubmit($generation);
    $job->assertReleased(4);
    $job->assertNotFailed();
    expectStillPending($generation);

    $job = runSubmit($generation, attempt: 2);
    $job->assertReleased(9);
    expectStillPending($generation);
})->with(retryableCreateErrors());

test('a Retry-After longer than the backoff sets the delay', function () {
    $generation = Generation::factory()->create();
    fakeCreateError('error-overloaded', 503, ['Retry-After' => '30']);

    runSubmit($generation)->assertReleased(30);

    expectStillPending($generation);
});

test('a provider limit or overload on the last attempt rejects the row as busy', function (string $fixture, int $status, string $code) {
    $generation = Generation::factory()->create();
    fakeCreateError($fixture, $status);

    $job = runSubmit($generation, attempt: 5);

    $job->assertNotReleased();
    $job->assertNotFailed();
    expectRejected($generation, FailureMessage::BUSY, $code);
})->with([
    'rate_limit_exceeded' => ['error-rate-limit-exceeded', 429, 'rate_limit_exceeded'],
    'overloaded' => ['error-overloaded', 503, 'overloaded'],
]);

test('an unknown outcome on the last attempt leaves the row pending and logs a warning', function (Closure $fake) {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    $fake();

    $job = runSubmit($generation, attempt: 5);

    $job->assertNotReleased();
    $job->assertNotFailed();
    expectStillPending($generation);
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
})->with([
    'an unknown 502' => [fn () => fakeCreateError('error-unknown-code', 502)],
    'an unknown 504' => [fn () => Http::fake([SUBMIT_URL => Http::response('Gateway Timeout', 504)])],
    'a timeout' => [fn () => fakeCreateTimeout()],
]);

test('an unknown outcome sets the marker of the row, and an answer that proves nothing created does not', function (Closure $fake, bool $marked) {
    $generation = Generation::factory()->create();
    $fake();

    runSubmit($generation)->assertReleased(4);

    expect($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())
        ->toBe($marked ? '2026-12-01 10:00:00' : null);
})->with([
    'a timeout' => [fn () => fakeCreateTimeout(), true],
    'an unknown 502' => [fn () => fakeCreateError('error-unknown-code', 502), true],
    'rate_limit_exceeded' => [fn () => fakeCreateError('error-rate-limit-exceeded', 429), false],
    'overloaded' => [fn () => fakeCreateError('error-overloaded', 503), false],
]);

test('after an unknown outcome on an earlier attempt, no last answer rejects the row', function (string $fixture, int $status) {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    Http::fake([SUBMIT_URL => Http::sequence()
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture($fixture), $status),
    ]);

    foreach (range(1, 4) as $attempt) {
        runSubmit($generation, attempt: $attempt)->assertReleased();
    }

    $job = runSubmit($generation, attempt: 5);

    $job->assertNotReleased();
    $job->assertNotFailed();
    Http::assertSentCount(5);
    expectStillPending($generation);
    expect($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
})->with([
    'rate_limit_exceeded' => ['error-rate-limit-exceeded', 429],
    'overloaded' => ['error-overloaded', 503],
    'invalid_api_key' => ['error-invalid-api-key', 401],
]);

test('any other throwable fails the job on its first try, logs the failure and the row stays pending', function (Closure $arrange, string $exception, bool $marked) {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    $arrange($generation);
    SubmitGeneration::dispatch($generation->id)->onConnection('database');

    expect(Artisan::call('queue:work', ['connection' => 'database', '--once' => true]))->toBe(0);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
    expectStillPending($generation);
    // A 2xx means Pixelforge created the generation, so no later answer may reject the row.
    expect($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())
        ->toBe($marked ? '2026-12-01 10:00:00' : null);
    // The exception handler reports the throwable too; one error is the log of failed().
    $log->shouldHaveReceived('error')->withArgs(
        fn (mixed $message, mixed $context = []) => is_array($context)
            && ($context['generation_id'] ?? null) === $generation->id
            && ($context['exception'] ?? null) === $exception,
    )->once();
})->with([
    'a 2xx body that does not map' => [fn (Generation $generation) => Http::fake([SUBMIT_URL => Http::response(['id' => 'gen_1'], 202)]), UnexpectedValueException::class, true],
    'a 202 of no known row' => [fn (Generation $generation) => Http::fake([SUBMIT_URL => Http::response(
        array_replace(pixelforgeFixture('generation-queued'), ['metadata' => ['local_id' => '0193a1b2-0000-7000-8000-000000000000']]),
        202,
    )]), UnknownGeneration::class, true],
    'a replayed 202 of succeeded with a negative rate' => [function (Generation $generation) {
        $body = pixelforgeFixture('generation-succeeded');
        $body['metadata'] = ['local_id' => $generation->id];
        $body['rates']['output_tokens'] = '-40.00';
        Http::fake([SUBMIT_URL => Http::response($body, 202, ['Idempotent-Replayed' => 'true'])]);
    }, InvalidRateException::class, true],
    'no Pixelforge configured' => [fn (Generation $generation) => config(['services.pixelforge.api_key' => null]), PixelforgeNotConfigured::class, false],
]);

/**
 * Rows of other users that hold the slots of the account.
 */
function fillSlots(int $count = 3): void
{
    Generation::factory()->count($count)->sequence(
        fn ($sequence) => $sequence->index % 2 === 0 ? ['status' => GenerationStatus::Queued] : ['status' => GenerationStatus::Processing],
    )->queued()->create();
}

/**
 * The one fresh job of a slot wait, checked once.
 */
function slotWaitJob(): SubmitGeneration
{
    $jobs = Queue::pushed(SubmitGeneration::class);
    expect($jobs)->toHaveCount(1);

    return $jobs->first();
}

/**
 * A slot wait: the row stays pending with its wait start, the job is not released (it would use a
 * try), and a fresh job of the row carries the error attempts.
 */
function expectSlotWait(SubmitGeneration $job, Generation $generation, string $waitingSince, int $errorAttempts): SubmitGeneration
{
    $job->assertNotReleased();
    $job->assertNotFailed();
    expectStillPending($generation);
    expect($generation->fresh()?->waiting_since?->toDateTimeString())->toBe($waitingSince)
        ->and($generation->fresh()?->updated_at?->toDateTimeString())->toBe(now()->toDateTimeString());

    $next = slotWaitJob();
    expect($next->generationId)->toBe($generation->id)
        ->and($next->priorErrorAttempts)->toBe($errorAttempts);

    return $next;
}

test('the local gate sends no request while our rows fill the slots, and waits for a slot', function () {
    Queue::fake();
    fillSlots();
    $generation = Generation::factory()->create(['updated_at' => now()->subMinute()]);
    Http::fake();

    $job = runSubmit($generation);

    Http::assertNothingSent();
    $next = expectSlotWait($job, $generation, '2026-12-01 10:00:00', 0);
    expect($next->delay)->toBeBetween(5, 10);
});

test('the local gate counts queued and processing rows only, against the configured limit', function (int $limit, int $inFlight, bool $waits) {
    Queue::fake();
    config(['services.pixelforge.slot_wait.limit' => $limit]);
    fillSlots($inFlight);
    Generation::factory()->succeeded()->create();
    Generation::factory()->failed()->create();
    Generation::factory()->rejected()->create();
    Generation::factory()->create();
    $generation = Generation::factory()->create();
    fakeCreate($generation);

    runSubmit($generation);

    if ($waits) {
        Http::assertNothingSent();
        Queue::assertPushed(SubmitGeneration::class, 1);
    } else {
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
        expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
    }
})->with([
    '2 of 3' => [3, 2, false],
    '3 of 3' => [3, 3, true],
    '4 of 3' => [3, 4, true],
    '3 of 4' => [4, 3, false],
    '1 of 1' => [1, 1, true],
]);

test('a row whose poll has failed for give_up_seconds holds no local slot; the waits ahead count as before', function (int $failingFor, int $waitsAhead, bool $waits) {
    Queue::fake();
    fillSlots(1);
    Generation::factory()->processing()->create([
        'poll_failing_since' => now()->subSeconds($failingFor),
        'poll_next_at' => now()->addHour(),
    ]);
    Generation::factory()->count($waitsAhead)->create(['waiting_since' => now()->subMinute()]);
    $generation = Generation::factory()->create(['waiting_since' => now()]);
    fakeCreate($generation);

    runSubmit($generation);

    if ($waits) {
        Http::assertNothingSent();
        Queue::assertPushed(SubmitGeneration::class, 1);
    } else {
        Http::assertSentCount(1);
        expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
    }
})->with([
    'failing 599 s, 1 wait ahead' => [599, 1, true],
    'failing 600 s, 1 wait ahead' => [600, 1, false],
    'failing a day, 1 wait ahead' => [86400, 1, false],
    'failing a day, 2 waits ahead' => [86400, 2, true],
]);

test('give_up_seconds of the gate comes from the config', function () {
    Queue::fake();
    config(['services.pixelforge.poll.give_up_seconds' => 120]);
    fillSlots(2);
    Generation::factory()->queued()->create(['poll_failing_since' => now()->subSeconds(120)]);
    $generation = Generation::factory()->create();
    fakeCreate($generation);

    runSubmit($generation);

    Http::assertSentCount(1);
});

test('a free slot goes to the oldest wait, not to a new submit', function () {
    Queue::fake();
    fillSlots(2);
    $older = Generation::factory()->create(['waiting_since' => now()->subMinute()]);
    $fresh = Generation::factory()->create();
    fakeCreate($older);

    $job = runSubmit($fresh);

    Http::assertNothingSent();
    expectSlotWait($job, $fresh, '2026-12-01 10:00:00', 0);

    runSubmit($older);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$older->id]);
    expect($older->fresh()?->status)->toBe(GenerationStatus::Queued);
});

test('the rows that wait ahead count against the limit', function (array $aheadOffsets, ?int $ownOffset, bool $waits) {
    Queue::fake();
    fillSlots(1);
    foreach ($aheadOffsets as $offset) {
        Generation::factory()->create(['waiting_since' => now()->subSeconds($offset)]);
    }
    $generation = Generation::factory()->create([
        'waiting_since' => $ownOffset === null ? null : now()->subSeconds($ownOffset),
    ]);
    fakeCreate($generation);

    runSubmit($generation);

    if ($waits) {
        Http::assertNothingSent();
        Queue::assertPushed(SubmitGeneration::class, 1);
    } else {
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }
})->with([
    'one wait ahead of a new row leaves a slot' => [[60], null, false],
    'two waits ahead of a new row fill the slots' => [[60, 30], null, true],
    'two waits ahead of a waiting row fill the slots' => [[60, 30], 10, true],
    'later waits are behind the oldest row' => [[30, 10], 60, false],
    'a wait past its time limit is not ahead' => [[600, 30], null, false],
]);

test('of two waits that started in the same second, the lower id is ahead', function (string $otherId, bool $waits) {
    Queue::fake();
    fillSlots(2);
    Generation::factory()->create(['id' => $otherId, 'waiting_since' => now()->subSeconds(30)]);
    $generation = Generation::factory()->create([
        'id' => '00000000-0000-7000-8000-000000000002',
        'waiting_since' => now()->subSeconds(30),
    ]);
    fakeCreate($generation);

    runSubmit($generation);

    if ($waits) {
        Http::assertNothingSent();
        Queue::assertPushed(SubmitGeneration::class, 1);
    } else {
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }
})->with([
    'a tied wait with a lower id is ahead' => ['00000000-0000-7000-8000-000000000001', true],
    'a tied wait with a higher id is behind' => ['00000000-0000-7000-8000-000000000003', false],
]);

test('only pending rows count as waits ahead', function () {
    Queue::fake();
    fillSlots(1);
    Generation::factory()->succeeded()->create(['waiting_since' => now()->subSeconds(30)]);
    Generation::factory()->rejected()->create(['waiting_since' => now()->subSeconds(30)]);
    Generation::factory()->queued()->create(['waiting_since' => now()->subSeconds(30)]);
    $generation = Generation::factory()->create();
    fakeCreate($generation);

    runSubmit($generation);

    Http::assertSentCount(1);
    Queue::assertNothingPushed();
    expect($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
});

test('a 429 concurrency_limit_exceeded is a slot wait, with the delay from Retry-After', function (array $headers, int $min, int $max) {
    Queue::fake();
    $generation = Generation::factory()->create(['updated_at' => now()->subMinute()]);
    fakeCreateError('error-concurrency-limit-exceeded', 429, $headers);

    $job = runSubmit($generation);

    Http::assertSentCount(1);
    $next = expectSlotWait($job, $generation, '2026-12-01 10:00:00', 0);
    expect($next->delay)->toBeBetween($min, $max)
        ->and($generation->fresh()?->submit_outcome_unknown_at)->toBeNull();
})->with([
    'no Retry-After' => [[], 5, 10],
    'a short Retry-After' => [['Retry-After' => '2'], 5, 10],
    'a long Retry-After' => [['Retry-After' => '30'], 30, 30],
    'a Retry-After over the clamp' => [['Retry-After' => '5000'], 600, 600],
]);

test('a slot wait keeps the start of the wait and moves updated_at', function (Closure $arrange) {
    Queue::fake();
    $generation = Generation::factory()->create([
        'waiting_since' => now()->subSeconds(599),
        'updated_at' => now()->subSeconds(20),
    ]);
    $arrange($generation);

    $job = runSubmit($generation);

    expectSlotWait($job, $generation, '2026-12-01 09:50:01', 0);
})->with([
    'the local gate' => [fn () => fillSlots()],
    'a 429' => [fn () => fakeCreateError('error-concurrency-limit-exceeded', 429)],
]);

test('a slot wait carries the error attempts so far, and does not count as one', function () {
    Queue::fake();
    fillSlots();
    $generation = Generation::factory()->create();

    // The 3rd try of a job whose jobs before had 1 error: 2 errors before this slot wait.
    $job = runSubmit($generation, attempt: 3, priorErrorAttempts: 1);

    expectSlotWait($job, $generation, '2026-12-01 10:00:00', 3);
});

test('a slot wait past the limit rejects the row as busy and frees the hold', function (Closure $arrange) {
    Queue::fake();
    $generation = Generation::factory()->create(['waiting_since' => now()->subSeconds(600)]);
    $arrange($generation);

    $job = runSubmit($generation);

    $job->assertNotReleased();
    $job->assertNotFailed();
    Queue::assertNothingPushed();
    expectRejected($generation, FailureMessage::BUSY, 'concurrency_limit_exceeded');
})->with([
    'the local gate' => [fn () => fillSlots()],
    'a 429' => [fn () => fakeCreateError('error-concurrency-limit-exceeded', 429)],
]);

test('the wait limit comes from the config', function () {
    Queue::fake();
    config(['services.pixelforge.slot_wait.max_seconds' => 60]);
    fillSlots();
    $generation = Generation::factory()->create(['waiting_since' => now()->subSeconds(60)]);

    runSubmit($generation);

    expectRejected($generation, FailureMessage::BUSY, 'concurrency_limit_exceeded');
});

test('a slot wait past the limit after a create of unknown outcome leaves the row pending and logs a warning', function (Closure $arrange) {
    Queue::fake();
    $log = Log::spy();
    $generation = Generation::factory()->create([
        'waiting_since' => now()->subMinutes(11),
        'submit_outcome_unknown_at' => now()->subMinutes(12),
    ]);
    $arrange($generation);

    $job = runSubmit($generation);

    $job->assertNotReleased();
    $job->assertNotFailed();
    Queue::assertNothingPushed();
    expectStillPending($generation);
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
})->with([
    'the local gate' => [fn () => fillSlots()],
    'a 429' => [fn () => fakeCreateError('error-concurrency-limit-exceeded', 429)],
]);

test('another retryable error gets the delay of the error attempts only', function () {
    Queue::fake();
    $generation = Generation::factory()->create(['waiting_since' => now()->subMinutes(2)]);
    fakeCreateError('error-overloaded', 503);

    // The 1st try of a fresh job after a slot wait, with 1 error before: error attempt 2.
    $job = runSubmit($generation, attempt: 1, priorErrorAttempts: 1);

    $job->assertReleased(9);
    Queue::assertNothingPushed();
    expectStillPending($generation);
});

test('the error budget stays max_attempts across slot waits', function () {
    Queue::fake();
    $generation = Generation::factory()->create(['waiting_since' => now()->subMinutes(2)]);
    fakeCreateError('error-overloaded', 503);

    // 4 errors before, then this one: the 5th error attempt gives up.
    $job = runSubmit($generation, attempt: 2, priorErrorAttempts: 3);

    $job->assertNotReleased();
    expectRejected($generation, FailureMessage::BUSY, 'overloaded');
});

test('a create after a slot wait moves the row on and keeps the wait start as a record', function () {
    Queue::fake();
    $generation = Generation::factory()->create(['waiting_since' => now()->subMinutes(3)]);
    fakeCreate($generation);

    runSubmit($generation)->assertNotReleased();

    Queue::assertNothingPushed();
    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Queued)
        ->and($row?->waiting_since?->toDateTimeString())->toBe('2026-12-01 09:57:00');
});

test('the tries of the queue do not end a slot wait', function () {
    fillSlots();
    $generation = Generation::factory()->create();
    SubmitGeneration::dispatch($generation->id)->onConnection('database');
    $tries = (new SubmitGeneration($generation->id))->tries();

    // More slot waits than tries, each picked up by the worker when it is due.
    foreach (range(1, $tries + 3) as $wait) {
        expect(Artisan::call('queue:work', ['connection' => 'database', '--once' => true]))->toBe(0);
        $this->travel(10)->seconds();
    }

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('attempts'))->toBe(0);
    expectStillPending($generation);
    expect($generation->fresh()?->waiting_since?->toDateTimeString())->toBe('2026-12-01 10:00:00');
});

test('a slot wait on the sync queue ends the job, with no nested run', function () {
    // With a wait limit of 0, a nested run would end the wait at once, so the test ends either way.
    config(['queue.default' => 'sync', 'services.pixelforge.slot_wait.max_seconds' => 0]);
    fillSlots();
    $generation = Generation::factory()->create();
    Http::fake();
    $runs = 0;
    Event::listen(JobProcessing::class, function () use (&$runs) {
        $runs++;
    });

    SubmitGeneration::dispatch($generation->id);

    expect($runs)->toBe(1);
    Http::assertNothingSent();
    expectStillPending($generation);
    expect($generation->fresh()?->waiting_since?->toDateTimeString())->toBe('2026-12-01 10:00:00');
});

/**
 * Fakes the create with the given answer, and records the create_sent_at of the row as stored
 * while the call is in flight.
 *
 * @param  Closure(): mixed  $answer
 * @param  list<string|null>  $seen
 */
function fakeCreateSeeingMarker(Generation $generation, Closure $answer, array &$seen): void
{
    Http::fake([SUBMIT_URL => function () use ($generation, $answer, &$seen) {
        $seen[] = Generation::query()->find($generation->id)?->create_sent_at?->toDateTimeString();

        return $answer();
    }]);
}

/**
 * A 202 body of the row: a generation fixture with its local_id.
 *
 * @return array<string, mixed>
 */
function createdBody(Generation $generation, string $fixture = 'generation-queued'): array
{
    $body = pixelforgeFixture($fixture);
    $body['metadata'] = ['local_id' => $generation->id];

    return $body;
}

/**
 * The answers of a create a retry may get before the replay check (ADR 0008).
 *
 * @return array<string, array{string, int}>
 */
function answersBeforeTheReplay(): array
{
    return [
        'overloaded' => ['error-overloaded', 503],
        'invalid_api_key' => ['error-invalid-api-key', 401],
        'rate_limit_exceeded' => ['error-rate-limit-exceeded', 429],
    ];
}

test('a create is sent with create_sent_at set, and any answer clears it', function (Closure $answer, bool $marked) {
    Queue::fake();
    $generation = Generation::factory()->create();
    $seen = [];
    fakeCreateSeeingMarker($generation, fn () => $answer($generation), $seen);

    try {
        runSubmit($generation);
    } catch (UnexpectedValueException) {
        // A 2xx that does not map fails the job.
    }

    $row = $generation->fresh();
    expect($seen)->toBe(['2026-12-01 10:00:00'])
        ->and($row?->create_sent_at)->toBeNull()
        ->and($row?->submit_outcome_unknown_at?->toDateTimeString())->toBe($marked ? '2026-12-01 10:00:00' : null);
})->with([
    'a 202' => [fn (Generation $generation) => Http::response(createdBody($generation), 202), false],
    'a 2xx body that does not map' => [fn () => Http::response(['id' => 'gen_1'], 202), true],
    'content_policy_violation' => [fn () => Http::response(pixelforgeFixture('error-content-policy-violation'), 400), false],
    'invalid_api_key' => [fn () => Http::response(pixelforgeFixture('error-invalid-api-key'), 401), false],
    'rate_limit_exceeded' => [fn () => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429), false],
    'concurrency_limit_exceeded' => [fn () => Http::response(pixelforgeFixture('error-concurrency-limit-exceeded'), 429), false],
    'overloaded' => [fn () => Http::response(pixelforgeFixture('error-overloaded'), 503), false],
    'an unknown 502' => [fn () => Http::response(pixelforgeFixture('error-unknown-code'), 502), true],
    'a timeout' => [fn () => Http::failedConnection('cURL error 28: Operation timed out'), true],
]);

test('a 2xx is applied while create_sent_at is still stored, and the marker is cleared after', function () {
    $generation = Generation::factory()->create();
    Http::fake([SUBMIT_URL => Http::response(createdBody($generation), 202)]);
    $seen = [];
    Generation::updated(function (Generation $row) use ($generation, &$seen) {
        if ($row->id === $generation->id && $row->wasChanged('status') && $row->status === GenerationStatus::Queued) {
            $seen[] = Generation::query()->find($row->id)?->create_sent_at?->toDateTimeString();
        }
    });

    runSubmit($generation)->assertNotFailed();

    // A worker that dies between the apply and the clear leaves the marker set.
    expect($seen)->toBe(['2026-12-01 10:00:00'])
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Queued)
        ->and($generation->fresh()?->create_sent_at)->toBeNull();
});

test('a job that starts on a row with create_sent_at set marks the outcome unknown, then sends again with the same key', function (?string $unknownSince, string $expected) {
    $generation = Generation::factory()->create([
        'create_sent_at' => now()->subMinutes(11),
        'submit_outcome_unknown_at' => $unknownSince,
    ]);
    $seen = [];
    $marks = [];
    Http::fake([SUBMIT_URL => function () use ($generation, &$seen, &$marks) {
        $row = Generation::query()->find($generation->id);
        $seen[] = $row?->create_sent_at?->toDateTimeString();
        $marks[] = $row?->submit_outcome_unknown_at?->toDateTimeString();

        return Http::response(pixelforgeFixture('error-overloaded'), 503);
    }]);

    runSubmit($generation)->assertReleased(4);

    // The mark is stored before the create is sent, with the new create in flight.
    expect($marks)->toBe([$expected])
        ->and($seen)->toBe(['2026-12-01 10:00:00'])
        ->and($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())->toBe($expected)
        ->and($generation->fresh()?->create_sent_at)->toBeNull();
    Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$generation->id]);
    Http::assertSentCount(1);
})->with([
    'no earlier unknown outcome' => [null, '2026-12-01 10:00:00'],
    'an earlier unknown outcome' => ['2026-12-01 09:30:00', '2026-12-01 09:30:00'],
]);

test('after a crash mid-call, an answer checked before the replay on the first attempt leaves the row pending', function (string $fixture, int $status) {
    $log = Log::spy();
    $generation = Generation::factory()->create(['create_sent_at' => now()->subMinutes(11)]);
    fakeCreateError($fixture, $status);

    $job = runSubmit($generation);

    // A retryable answer releases the job; a final one (401) gives up with a warning, as today.
    if ($status === 401) {
        $job->assertNotReleased();
        $log->shouldHaveReceived('warning')->once();
    } else {
        $job->assertReleased(4);
        $log->shouldNotHaveReceived('warning');
    }
    $job->assertNotFailed();
    expectStillPending($generation);
    expect($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
})->with(answersBeforeTheReplay());

test('after a crash mid-call, an answer checked before the replay on the last attempt leaves the row pending and logs a warning', function (string $fixture, int $status) {
    $log = Log::spy();
    $generation = Generation::factory()->create(['create_sent_at' => now()->subMinutes(11)]);
    fakeCreateError($fixture, $status);

    $job = runSubmit($generation, attempt: 5);

    $job->assertNotReleased();
    $job->assertNotFailed();
    expectStillPending($generation);
    expect($generation->fresh()?->create_sent_at)->toBeNull();
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
})->with(answersBeforeTheReplay());

test('after a crash mid-call, no answer of a later attempt rejects the row', function (string $fixture, int $status) {
    $generation = Generation::factory()->create(['create_sent_at' => now()->subMinutes(11)]);
    Http::fake([SUBMIT_URL => Http::sequence()
        ->push(pixelforgeFixture('error-overloaded'), 503)
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture('error-overloaded'), 503)
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture($fixture), $status),
    ]);

    foreach (range(1, 4) as $attempt) {
        runSubmit($generation, attempt: $attempt)->assertReleased();
        expectStillPending($generation);
    }

    runSubmit($generation, attempt: 5)->assertNotReleased();

    Http::assertSentCount(5);
    expectStillPending($generation);
})->with(answersBeforeTheReplay());

test('after a crash mid-call, a replay is applied and clears create_sent_at', function () {
    $generation = Generation::factory()->create(['create_sent_at' => now()->subMinutes(11)]);
    fakeCreate($generation, 'generation-queued', ['Idempotent-Replayed' => 'true']);

    $job = runSubmit($generation);

    $job->assertNotReleased();
    $job->assertNotFailed();
    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Queued)
        ->and($row?->pixelforge_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($row?->create_sent_at)->toBeNull();
});

test('with no crash, a plain 503 on the last attempt rejects the row as busy and clears create_sent_at', function () {
    $generation = Generation::factory()->create();
    fakeCreateError('error-overloaded', 503);

    runSubmit($generation, attempt: 5)->assertNotReleased();

    expectRejected($generation, FailureMessage::BUSY, 'overloaded');
    expect($generation->fresh()?->create_sent_at)->toBeNull()
        ->and($generation->fresh()?->submit_outcome_unknown_at)->toBeNull();
});

test('a slot wait of the local gate sends no create and does not set create_sent_at', function () {
    Queue::fake();
    fillSlots();
    $generation = Generation::factory()->create();
    Http::fake();

    runSubmit($generation);

    Http::assertNothingSent();
    expect($generation->fresh()?->create_sent_at)->toBeNull()
        ->and($generation->fresh()?->submit_outcome_unknown_at)->toBeNull();
});

test('after a crash mid-call, a slot wait past the limit leaves the row pending', function () {
    Queue::fake();
    fillSlots();
    $generation = Generation::factory()->create([
        'create_sent_at' => now()->subMinutes(11),
        'waiting_since' => now()->subSeconds(600),
    ]);
    Http::fake();

    runSubmit($generation)->assertNotReleased();

    Http::assertNothingSent();
    expectStillPending($generation);
    expect($generation->fresh()?->submit_outcome_unknown_at?->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($generation->fresh()?->create_sent_at)->toBeNull();
});
