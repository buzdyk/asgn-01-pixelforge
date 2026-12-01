<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pixelforge\GenerationStatus;
use App\Models\FakeGeneration;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Fake\AdvanceFakeGeneration;
use App\Pixelforge\Fake\FakePixelforge;
use App\Pixelforge\Fake\FakeWebhookSender;
use App\Pixelforge\Fake\RetryFakeWebhook;
use App\Pixelforge\Webhooks\SignatureVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Pixelforge\Fake\FakeRows;
use Tests\Feature\Pixelforge\Fake\WebhookDeliveries;

const FAKE_WEBHOOK_SECRET = 'whsec_fake_lifecycle_test';

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => FAKE_WEBHOOK_SECRET]);
    $this->travelTo(CarbonImmutable::parse('2026-11-04 14:03:11'));
    Queue::fake();
});

afterEach(function () {
    Lottery::determineResultsNormally();
    AdvanceFakeGeneration::drawSecondsUsing(null);
});

/**
 * Create a generation on the fake and return its row.
 *
 * @param  list<string>  $referenceImages
 */
function createFake(string $prompt = 'A lighthouse on a cliff at dawn', array $referenceImages = []): FakeGeneration
{
    $generation = FakeRows::pixelforge()->createGeneration(
        new CreateGenerationParams($prompt, GenerationSize::Landscape, GenerationQuality::High, $referenceImages),
        (string) Str::uuid(),
    );

    return FakeGeneration::query()->findOrFail($generation->id);
}

/**
 * The one pushed job of the generation with the target, checked once.
 */
function pushedJob(string $id, GenerationStatus $target): AdvanceFakeGeneration
{
    $jobs = Queue::pushed(AdvanceFakeGeneration::class, fn (AdvanceFakeGeneration $job) => $job->id === $id && $job->target === $target);

    expect($jobs)->toHaveCount(1);

    return $jobs->first();
}

/** The time that a pushed job is due: its delay is a time, not a count of seconds. */
function dueAt(AdvanceFakeGeneration $job): CarbonImmutable
{
    expect($job->delay)->toBeInstanceOf(CarbonImmutable::class);

    return $job->delay instanceof CarbonImmutable ? $job->delay : throw new LogicException('The delay is not a time.');
}

/** The delay of a pushed job, in seconds after the create. */
function delayAfterCreate(AdvanceFakeGeneration $job, FakeGeneration $generation): int
{
    return (int) $generation->created_at->diffInSeconds(dueAt($job));
}

/** The delay of the end job, in seconds after the generation started processing. */
function delayAfterStart(AdvanceFakeGeneration $job, FakeGeneration $generation): int
{
    $startedAt = $generation->started_at ?? throw new LogicException('The generation has not started.');

    return (int) $startedAt->diffInSeconds(dueAt($job));
}

/** Run a pushed job by hand at the time it is due, as the worker would. */
function runAtDelay(AdvanceFakeGeneration $job): void
{
    Carbon::setTestNow(dueAt($job));
    app()->call($job->handle(...));
}

/** Create, then run the processing job and the end job; returns the row after the end. */
function runLifecycle(string $prompt, GenerationStatus $end = GenerationStatus::Succeeded): FakeGeneration
{
    $generation = createFake($prompt);
    runAtDelay(pushedJob($generation->id, GenerationStatus::Processing));
    runAtDelay(pushedJob($generation->id, $end));

    return $generation->refresh();
}

it('dispatches the move to processing 1 to 3 s after the create, and sends no queued event', function () {
    $deliveries = WebhookDeliveries::record();

    $generation = createFake();

    expect(delayAfterCreate(pushedJob($generation->id, GenerationStatus::Processing), $generation))->toBeBetween(1, 3)
        ->and(Queue::pushed(AdvanceFakeGeneration::class))->toHaveCount(1)
        ->and($deliveries->all)->toBe([]);
});

it('dispatches nothing for a replayed create', function () {
    $params = new CreateGenerationParams('A cat');
    FakeRows::pixelforge()->createGeneration($params, 'key-1');
    FakeRows::pixelforge()->createGeneration($params, 'key-1');

    Queue::assertPushed(AdvanceFakeGeneration::class, 1);
});

it('moves to processing, sends generation.processing and dispatches the end', function (string $prompt, int $min, int $max) {
    $deliveries = WebhookDeliveries::record();
    $generation = createFake($prompt);
    $job = pushedJob($generation->id, GenerationStatus::Processing);

    runAtDelay($job);
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->started_at?->equalTo(dueAt($job)))->toBeTrue()
        ->and($deliveries->types())->toBe(['generation.processing'])
        ->and($deliveries->all[0]['status'])->toBe(200)
        ->and($deliveries->event(0)['data']['object'])->toEqual($generation->toApi())
        ->and(delayAfterStart(pushedJob($generation->id, GenerationStatus::Succeeded), $generation))->toBeBetween($min, $max);
})->with([
    'no keyword' => ['A lighthouse', 5, 30],
    '[slow]' => ['A lighthouse [SLOW]', 60, 90],
]);

it('dispatches each move at the bounds of its documented range', function (Closure $draw, string $prompt, int $start, int $end) {
    AdvanceFakeGeneration::drawSecondsUsing($draw);
    $generation = createFake($prompt);
    $processing = pushedJob($generation->id, GenerationStatus::Processing);
    runAtDelay($processing);

    expect(delayAfterCreate($processing, $generation))->toBe($start)
        ->and(delayAfterStart(pushedJob($generation->id, GenerationStatus::Succeeded), $generation->refresh()))->toBe($end);
})->with([
    'the min draw' => [fn (int $min, int $max) => $min, 'A lighthouse', 1, 5],
    'the max draw' => [fn (int $min, int $max) => $max, 'A lighthouse', 3, 30],
    'the min draw, [slow]' => [fn (int $min, int $max) => $min, 'A lighthouse [slow]', 1, 60],
    'the max draw, [slow]' => [fn (int $min, int $max) => $max, 'A lighthouse [slow]', 3, 90],
]);

it('ends [slow] [fail] as failed 60 to 90 s after started_at', function () {
    $generation = createFake('A lighthouse [slow] [fail]');
    runAtDelay(pushedJob($generation->id, GenerationStatus::Processing));

    expect(delayAfterStart(pushedJob($generation->id, GenerationStatus::Failed), $generation->refresh()))->toBeBetween(60, 90);
});

it('counts the end from started_at when the processing job runs late', function (string $prompt, GenerationStatus $end, int $min, int $max) {
    $generation = createFake($prompt);
    pushedJob($generation->id, GenerationStatus::Processing);

    // A busy worker runs the move to processing 2 min after the create, past any end counted from it.
    Carbon::setTestNow($generation->created_at->addSeconds(120));
    app()->call((new AdvanceFakeGeneration($generation->id, GenerationStatus::Processing))->handle(...));
    $generation->refresh();

    expect($generation->started_at?->equalTo($generation->created_at->addSeconds(120)))->toBeTrue()
        ->and(delayAfterStart(pushedJob($generation->id, $end), $generation))->toBeBetween($min, $max);
})->with([
    '[normal]' => ['A lighthouse', GenerationStatus::Succeeded, 5, 30],
    '[slow]' => ['A lighthouse [slow]', GenerationStatus::Succeeded, 60, 90],
    '[slow] [fail]' => ['A lighthouse [slow] [fail]', GenerationStatus::Failed, 60, 90],
]);

it('ends succeeded with the image, the usage and the rates of the create', function () {
    $deliveries = WebhookDeliveries::record();
    $generation = createFake('A lighthouse on a cliff at dawn', ['https://example.com/a.png', 'https://example.com/b.png']);
    runAtDelay(pushedJob($generation->id, GenerationStatus::Processing));
    $end = pushedJob($generation->id, GenerationStatus::Succeeded);
    runAtDelay($end);
    $generation->refresh();

    $usage = $generation->usage ?? [];

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->started_at)->not->toBeNull()
        ->and($generation->completed_at?->equalTo(dueAt($end)))->toBeTrue()
        ->and($generation->toApi()['image_url'])->toStartWith(route('fake-pixelforge.image', $generation->id).'?expires=')
        ->and($generation->image_url_expires_at?->equalTo($generation->completed_at->addHours(24)))->toBeTrue()
        ->and($generation->rates)->toEqualCanonicalizing(FakePixelforge::RATES)
        ->and($generation->error)->toBeNull()
        ->and($usage['input_text_tokens'])->toBeBetween(7, 9) // ceil(31 / 4) = 8, ±15 %
        ->and($usage['input_image_tokens'])->toBe(2 * 765)
        ->and($usage['output_tokens'])->toBe(6450)
        ->and($usage['reasoning_tokens'])->toBeBetween(1000, 8000)
        ->and($usage['total_tokens'])->toBe($usage['input_text_tokens'] + $usage['input_image_tokens'] + $usage['output_tokens'] + $usage['reasoning_tokens'])
        ->and($deliveries->types())->toBe(['generation.processing', 'generation.succeeded'])
        ->and($deliveries->event(1)['data']['object'])->toEqual($generation->toApi());
});

it('ends failed with the error code of the case, no usage and no image', function (string $prompt, bool $randomFailures, Closure $lottery, string $code) {
    config(['services.pixelforge.fake.random_failures' => $randomFailures]);
    $lottery();
    $deliveries = WebhookDeliveries::record();

    $generation = runLifecycle($prompt, GenerationStatus::Failed);

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error['code'] ?? null)->toBe($code)
        ->and($generation->error['message'] ?? '')->not->toBe('')
        ->and($generation->usage)->toBeNull()
        ->and($generation->toApi()['image_url'])->toBeNull()
        ->and($generation->image_url_expires_at)->toBeNull()
        ->and($generation->started_at)->not->toBeNull()
        ->and($generation->completed_at)->not->toBeNull()
        ->and($deliveries->types())->toBe(['generation.processing', 'generation.failed'])
        ->and($deliveries->event(1)['data']['object'])->toEqual($generation->toApi());
})->with([
    '[fail]' => ['A lighthouse [Fail]', false, fn () => null, 'generation_failed'],
    '[fail] with random failures that never hit' => ['A lighthouse [fail]', true, fn () => Lottery::alwaysLose(), 'generation_failed'],
    // The draws: no duplicate of generation.processing, a failure, no duplicate of generation.failed.
    'a random failure' => ['A lighthouse', true, fn () => Lottery::fix([false, true, false]), 'internal_error'],
]);

it('rolls no random failure with the flag off or with [succeed]', function (bool $randomFailures, string $prompt) {
    config(['services.pixelforge.fake.random_failures' => $randomFailures]);
    Lottery::alwaysWin();

    $generation = runLifecycle($prompt);

    expect($generation->status)->toBe(GenerationStatus::Succeeded);
})->with([
    'flag off' => [false, 'A lighthouse'],
    '[succeed]' => [true, 'A lighthouse [SUCCEED]'],
]);

it('delivers each event of [duplicate] twice: same body, same id, attempt 1 then 2', function () {
    $deliveries = WebhookDeliveries::record();

    runLifecycle('A lighthouse [duplicate]');

    expect($deliveries->types())->toBe(['generation.processing', 'generation.processing', 'generation.succeeded', 'generation.succeeded'])
        ->and(array_column($deliveries->all, 'attempt'))->toBe(['1', '2', '1', '2'])
        ->and(array_column($deliveries->all, 'status'))->toBe([200, 200, 200, 200]);

    foreach ([[0, 1], [2, 3]] as [$first, $second]) {
        expect($deliveries->all[$second]['body'])->toBe($deliveries->all[$first]['body'])
            ->and($deliveries->all[$second]['event_id'])->toBe($deliveries->all[$first]['event_id'])
            ->and($deliveries->event($second)['id'])->toBe($deliveries->all[$first]['event_id']);
    }

    expect($deliveries->all[0]['event_id'])->not->toBe($deliveries->all[2]['event_id']);
});

it('sends generation.processing again with its first body after generation.succeeded for [reorder]', function () {
    $deliveries = WebhookDeliveries::record();

    runLifecycle('A lighthouse [reorder]');

    expect($deliveries->types())->toBe(['generation.processing', 'generation.succeeded', 'generation.processing'])
        ->and($deliveries->all[2]['body'])->toBe($deliveries->all[0]['body'])
        ->and($deliveries->all[2]['event_id'])->toBe($deliveries->all[0]['event_id'])
        ->and(array_column($deliveries->all, 'attempt'))->toBe(['1', '1', '2'])
        ->and(array_column($deliveries->all, 'status'))->toBe([200, 200, 200]);
});

it('does nothing when the row is already at or past the target', function (GenerationStatus $status, GenerationStatus $target) {
    $deliveries = WebhookDeliveries::record();
    $generation = FakeRows::store(['status' => $status, 'started_at' => null, 'completed_at' => null]);
    $before = $generation->refresh()->toApi();

    app()->call((new AdvanceFakeGeneration($generation->id, $target))->handle(...));

    expect($generation->refresh()->toApi())->toBe($before)
        ->and($deliveries->all)->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'processing to processing' => [GenerationStatus::Processing, GenerationStatus::Processing],
    'succeeded to processing' => [GenerationStatus::Succeeded, GenerationStatus::Processing],
    'failed to processing' => [GenerationStatus::Failed, GenerationStatus::Processing],
    'succeeded to succeeded' => [GenerationStatus::Succeeded, GenerationStatus::Succeeded],
    'failed to succeeded' => [GenerationStatus::Failed, GenerationStatus::Succeeded],
    'succeeded to failed' => [GenerationStatus::Succeeded, GenerationStatus::Failed],
    'queued to queued' => [GenerationStatus::Queued, GenerationStatus::Queued],
]);

it('does nothing for an unknown generation', function () {
    $deliveries = WebhookDeliveries::record();

    app()->call((new AdvanceFakeGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', GenerationStatus::Processing))->handle(...));

    expect($deliveries->all)->toBe([]);
    Queue::assertNothingPushed();
});

it('dispatches the end and queues a retry when the kernel throws on generation.processing', function () {
    $this->app->instance(FakeWebhookSender::class, new FakeWebhookSender(new class implements Kernel
    {
        public function bootstrap(): void {}

        public function handle($request): Response
        {
            throw $request->headers->get('Pixelforge-Event-Type') === 'generation.processing'
                ? new RuntimeException('The delivery of generation.processing failed.')
                : new LogicException('Only generation.processing is sent here.');
        }

        public function terminate($request, $response): void {}

        public function getApplication(): Application
        {
            return app();
        }
    }));
    $generation = createFake();

    runAtDelay(pushedJob($generation->id, GenerationStatus::Processing));

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and(delayAfterStart(pushedJob($generation->id, GenerationStatus::Succeeded), $generation))->toBeBetween(5, 30);
    Queue::assertPushed(RetryFakeWebhook::class, fn (RetryFakeWebhook $job) => $job->attempt === 2);
});

it('delivers generation.processing before the end on the sync queue, then resends it for [reorder]', function () {
    config(['queue.default' => 'sync']);
    Queue::fakeExcept([AdvanceFakeGeneration::class]);
    $deliveries = WebhookDeliveries::record();

    $generation = createFake('A lighthouse [succeed] [reorder]');

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($deliveries->types())->toBe(['generation.processing', 'generation.succeeded', 'generation.processing'])
        ->and($deliveries->all[2]['body'])->toBe($deliveries->all[0]['body'])
        ->and(array_column($deliveries->all, 'status'))->toBe([200, 200, 200]);
});

it('queues a retry of a non-2xx answer, and logs no warning before the last attempt', function () {
    $this->app->instance(SignatureVerifier::class, new class extends SignatureVerifier
    {
        public function verify(string $header, string $payload, string $secret, int $now): bool
        {
            return false;
        }
    });
    $log = Log::spy();
    $deliveries = WebhookDeliveries::record();
    $generation = createFake();

    runAtDelay(pushedJob($generation->id, GenerationStatus::Processing));

    expect($deliveries->all)->toHaveCount(1)
        ->and($deliveries->all[0]['status'])->toBe(400);

    $retry = Queue::pushed(RetryFakeWebhook::class)->sole();

    expect($retry->body)->toBe($deliveries->all[0]['body'])
        ->and($retry->attempt)->toBe(2)
        ->and($retry->delay instanceof CarbonImmutable && $retry->delay->equalTo(now()->addSeconds(10)))->toBeTrue();
    $log->shouldNotHaveReceived('warning', ['Fake Pixelforge webhook not delivered.', Mockery::any()]);
});

it('sends with no webhook secret set: the route answers 500 to each attempt and the warning logs only the event id, type, status and attempts', function () {
    config(['services.pixelforge.webhook_secret' => null]);
    $log = Log::spy();
    $deliveries = WebhookDeliveries::record();
    $sender = app(FakeWebhookSender::class);
    $generation = FakeRows::store(['status' => GenerationStatus::Processing]);

    $sender->send($generation->refresh(), FakeWebhookSender::PROCESSING);

    foreach (range(2, 6) as $attempt) {
        $retry = Queue::pushed(RetryFakeWebhook::class, fn (RetryFakeWebhook $job) => $job->attempt === $attempt)->sole();
        Carbon::setTestNow($retry->delay instanceof CarbonImmutable ? $retry->delay : null);
        app()->call($retry->handle(...));
    }

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and($deliveries->all)->toHaveCount(6)
        ->and(array_unique(array_column($deliveries->all, 'status')))->toBe([500]);

    $log->shouldHaveReceived('warning')
        ->with('Fake Pixelforge webhook not delivered.', [
            'event_id' => $deliveries->all[0]['event_id'],
            'type' => 'generation.processing',
            'status' => 500,
            'attempts' => 6,
        ])
        ->once();
    Queue::assertPushed(RetryFakeWebhook::class, 5);
});

it('signs each delivery as the docs say, with a fresh timestamp', function () {
    $deliveries = WebhookDeliveries::record();
    $generation = FakeRows::store(['status' => GenerationStatus::Processing, 'keywords' => ['duplicate']]);

    app(FakeWebhookSender::class)->send($generation->refresh(), 'generation.processing');

    $t = now()->getTimestamp();

    foreach ($deliveries->all as $delivery) {
        expect($delivery['signature'])->toBe('t='.$t.',v1='.hash_hmac('sha256', $t.'.'.$delivery['body'], FAKE_WEBHOOK_SECRET))
            ->and((new SignatureVerifier)->verify((string) $delivery['signature'], $delivery['body'], FAKE_WEBHOOK_SECRET, $t))->toBeTrue();
    }

    $event = $deliveries->event(0);

    expect($deliveries->all)->toHaveCount(2)
        ->and(array_keys($event))->toBe(['id', 'object', 'type', 'created_at', 'data'])
        ->and($event['id'])->toMatch('/^evt_[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($event['object'])->toBe('event')
        ->and($event['type'])->toBe('generation.processing')
        ->and($event['created_at'])->toBe('2026-11-04T14:03:11Z')
        ->and($event['data'])->toBe(['object' => $generation->toApi()])
        ->and($deliveries->all[0]['event_id'])->toBe($event['id'])
        ->and($deliveries->all[0]['type'])->toBe('generation.processing');

    // A resend of the same body later, as for [reorder], is signed at the time of its delivery.
    $this->travel(7)->seconds();
    app(FakeWebhookSender::class)->resend($generation, $deliveries->all[0]['body']);

    $later = now()->getTimestamp();
    $resent = $deliveries->all[2];

    expect($later)->toBe($t + 7)
        ->and($resent['body'])->toBe($deliveries->all[0]['body'])
        ->and($resent['signature'])->toBe('t='.$later.',v1='.hash_hmac('sha256', $later.'.'.$resent['body'], FAKE_WEBHOOK_SECRET))
        ->and($resent['status'])->toBe(200);
});

it('runs a create to the end, and the route answers 200 to each event', function (string $prompt, GenerationStatus $end, array $types) {
    $deliveries = WebhookDeliveries::record();

    $generation = runLifecycle($prompt, $end);

    expect($generation->status)->toBe($end)
        ->and($deliveries->types())->toBe($types)
        ->and(array_unique(array_column($deliveries->all, 'status')))->toBe([200]);
})->with([
    'succeeded' => ['A lighthouse', GenerationStatus::Succeeded, ['generation.processing', 'generation.succeeded']],
    'failed' => ['A lighthouse [fail]', GenerationStatus::Failed, ['generation.processing', 'generation.failed']],
    'all the delivery keywords' => ['A lighthouse [duplicate] [reorder]', GenerationStatus::Succeeded, [
        'generation.processing', 'generation.processing', 'generation.succeeded', 'generation.succeeded', 'generation.processing',
    ]],
]);
