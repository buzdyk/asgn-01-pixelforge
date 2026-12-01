<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Charge;
use App\Models\Generation;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\GenerationSync;
use App\Pixelforge\PixelforgeNotConfigured;
use App\Pixelforge\RetryPolicy;
use App\Pixelforge\UnknownGeneration;
use App\Pricing\InvalidRateException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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
function runSubmit(Generation $generation, int $attempt = 1): SubmitGeneration
{
    $fake = new FakeJob;
    $fake->attempts = $attempt;
    $job = (new SubmitGeneration($generation->id))->setJob($fake);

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
        'concurrency_limit_exceeded' => [fn () => fakeCreateError('error-concurrency-limit-exceeded', 429)],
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
    'content_policy_violation' => ['error-content-policy-violation', 400, SubmitGeneration::CONTENT_POLICY, 'content_policy_violation'],
    'validation_failed' => ['error-validation-failed', 422, 'The selected size is invalid.', 'validation_failed'],
    'daily_limit_exceeded' => ['error-daily-limit-exceeded', 429, SubmitGeneration::DAILY_LIMIT, 'daily_limit_exceeded'],
    'invalid_api_key' => ['error-invalid-api-key', 401, SubmitGeneration::GENERIC, 'invalid_api_key'],
    'not_found' => ['error-not-found', 404, SubmitGeneration::GENERIC, 'not_found'],
    'an unknown 4xx code' => ['error-unknown-code', 400, SubmitGeneration::GENERIC, 'some_future_code'],
]);

test('a daily limit is rejected at once, with no delay until midnight', function () {
    $generation = Generation::factory()->create();
    fakeCreateError('error-daily-limit-exceeded', 429, ['Retry-After' => '50400']);

    runSubmit($generation)->assertNotReleased();

    expectRejected($generation, SubmitGeneration::DAILY_LIMIT, 'daily_limit_exceeded');
});

test('a reused idempotency key rejects the row and logs an error with the generation id', function () {
    $log = Log::spy();
    $generation = Generation::factory()->create();
    fakeCreateError('error-idempotency-key-reused', 409);

    runSubmit($generation)->assertNotReleased();

    expectRejected($generation, SubmitGeneration::GENERIC, 'idempotency_key_reused');
    $log->shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => ($context['generation_id'] ?? null) === $generation->id,
    );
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
    expectRejected($generation, SubmitGeneration::BUSY, $code);
})->with([
    'rate_limit_exceeded' => ['error-rate-limit-exceeded', 429, 'rate_limit_exceeded'],
    'concurrency_limit_exceeded' => ['error-concurrency-limit-exceeded', 429, 'concurrency_limit_exceeded'],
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
