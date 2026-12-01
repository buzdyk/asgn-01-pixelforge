<?php

use App\Enums\GenerationStatus as AppStatus;
use App\Enums\Pixelforge\Fake\Keyword;
use App\Enums\Pixelforge\GenerationStatus;
use App\Models\Charge;
use App\Models\FakeGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Fake\FakeWebhookSender;
use App\Pixelforge\Fake\RetryFakeWebhook;
use App\Pixelforge\Webhooks\SignatureVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;
use Tests\Feature\Pixelforge\Fake\FakeQueue;
use Tests\Feature\Pixelforge\Fake\FakeRows;
use Tests\Feature\Pixelforge\Fake\ScriptedKernel;
use Tests\Feature\Pixelforge\Fake\WebhookDeliveries;
use Tests\TestCase;

const DELIVERY_TEST_SECRET = 'whsec_fake_delivery_test';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => DELIVERY_TEST_SECRET,
        'services.pixelforge.fake.random_failures' => false,
        'services.pixelforge.fake.webhooks' => true,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-11-04 14:03:11'));
    Queue::fake();
});

afterEach(fn () => Lottery::determineResultsNormally());

/** Send one generation.processing event of a processing row through a kernel that answers by the script. */
function sendScripted(string $script, ?Keyword $keyword = null): ScriptedKernel
{
    $kernel = new ScriptedKernel($script);
    app()->instance(FakeWebhookSender::class, new FakeWebhookSender($kernel));
    $generation = FakeRows::store(['status' => GenerationStatus::Processing, 'keywords' => $keyword === null ? [] : [$keyword->value]]);

    app(FakeWebhookSender::class)->send($generation->refresh(), FakeWebhookSender::PROCESSING);

    return $kernel;
}

/** Run each pushed RetryFakeWebhook at the time it is due, in the order pushed, until no new one. */
function runWebhookRetries(): void
{
    for ($done = 0; ($jobs = Queue::pushed(RetryFakeWebhook::class)->values())->count() > $done; $done++) {
        $job = $jobs[$done];
        Carbon::setTestNow($job->delay instanceof CarbonImmutable ? $job->delay : throw new LogicException('The delay is not a time.'));
        app()->call($job->handle(...));
    }
}

/**
 * The seconds from each request to the next.
 *
 * @return list<int>
 */
function gaps(ScriptedKernel $kernel): array
{
    $times = array_column($kernel->requests, 'at');

    return array_map(fn (int $i): int => $times[$i + 1] - $times[$i], array_keys(array_slice($times, 1)));
}

/** Submit a generation in the app as a user does, and run the queue until it is empty. */
function submitAndRunQueue(TestCase $test, string $prompt): Generation
{
    $test->actingAs(User::factory()->withCredits()->create())->post(route('generations.store'), [
        'prompt' => $prompt,
        'size' => '1024x1024',
        'quality' => 'low',
    ])->assertRedirect(route('history'));

    FakeQueue::runUntilEmpty();

    return Generation::query()->sole();
}

it('retries a failed delivery 10 s, 30 s, 2 min, 10 min and 15 min after the attempt before it, then logs one warning', function (string $answer) {
    $log = Log::spy();

    $kernel = sendScripted(implode(' ', array_fill(0, 6, $answer)));
    runWebhookRetries();

    $requests = $kernel->requests;

    expect($requests)->toHaveCount(6)
        ->and(array_column($requests, 'attempt'))->toBe(['1', '2', '3', '4', '5', '6'])
        ->and(array_unique(array_column($requests, 'body')))->toBe([$requests[0]['body']])
        ->and(array_unique(array_column($requests, 'event_id')))->toBe([$requests[0]['event_id']])
        ->and(gaps($kernel))->toBe([10, 30, 120, 600, 900])
        ->and(Queue::pushed(RetryFakeWebhook::class)->map(fn (RetryFakeWebhook $job) => $job->attempt)->values()->all())->toBe([2, 3, 4, 5, 6]);

    foreach ($requests as $request) {
        $t = $request['at'];
        expect($request['signature'])->toBe('t='.$t.',v1='.hash_hmac('sha256', $t.'.'.$request['body'], DELIVERY_TEST_SECRET))
            ->and((new SignatureVerifier)->verify((string) $request['signature'], $request['body'], DELIVERY_TEST_SECRET, $t))->toBeTrue();
    }

    $log->shouldHaveReceived('warning')
        ->with('Fake Pixelforge webhook not delivered.', [
            'event_id' => $requests[0]['event_id'],
            'type' => 'generation.processing',
            'status' => $answer === 'throw' ? null : (int) $answer,
            'attempts' => 6,
        ])
        ->once();
})->with([
    '500' => ['500'],
    '400' => ['400'],
    '302' => ['302'],
    'a throw' => ['throw'],
]);

it('stops at the first 2xx: no more retries and no warning', function (string $script, int $retries) {
    $log = Log::spy();

    $kernel = sendScripted($script);
    runWebhookRetries();

    $count = count(explode(' ', $script));

    expect($kernel->requests)->toHaveCount($count)
        ->and(array_column($kernel->requests, 'attempt'))->toBe(array_map('strval', range(1, $count)));
    Queue::assertPushed(RetryFakeWebhook::class, $retries);
    $log->shouldNotHaveReceived('warning');
})->with([
    'a 200' => ['200', 0],
    'a 204' => ['204', 0],
    '500, a throw, then 200' => ['500 throw 200', 2],
]);

it('reports the exception of a kernel that throws, and retries the delivery', function () {
    Exceptions::fake();

    $kernel = sendScripted('throw');

    expect($kernel->requests)->toHaveCount(1);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The kernel threw.');
    Queue::assertPushed(RetryFakeWebhook::class, 1);
});

it('retries [duplicate] only after the second immediate delivery fails, and goes on from attempt 3', function (string $script, array $gaps) {
    $kernel = sendScripted($script, Keyword::Duplicate);
    runWebhookRetries();

    expect(array_column($kernel->requests, 'attempt'))->toBe(array_map('strval', range(1, count(explode(' ', $script)))))
        ->and(gaps($kernel))->toBe($gaps)
        ->and(array_unique(array_column($kernel->requests, 'body')))->toHaveCount(1);
})->with([
    'the first fails' => ['500 200', [0]],
    'the second fails' => ['200 500 200', [0, 30]],
    'all fail: 6 attempts in all' => ['500 500 500 500 500 500', [0, 30, 120, 600, 900]],
]);

it('delivers an event twice at random, drawn once per event: same body, same id, attempt 1 then 2', function () {
    config(['services.pixelforge.fake.random_failures' => true]);
    // One draw for each event; a third draw would throw.
    Lottery::fix([true, false]);
    $kernel = new ScriptedKernel('200 200 200');
    app()->instance(FakeWebhookSender::class, new FakeWebhookSender($kernel));
    $generation = FakeRows::store(['status' => GenerationStatus::Processing])->refresh();

    app(FakeWebhookSender::class)->send($generation, FakeWebhookSender::PROCESSING);
    app(FakeWebhookSender::class)->send($generation, FakeWebhookSender::PROCESSING);

    $requests = $kernel->requests;

    expect(array_column($requests, 'attempt'))->toBe(['1', '2', '1'])
        ->and($requests[1]['body'])->toBe($requests[0]['body'])
        ->and($requests[1]['event_id'])->toBe($requests[0]['event_id'])
        ->and($requests[2]['event_id'])->not->toBe($requests[0]['event_id']);
    Queue::assertNotPushed(RetryFakeWebhook::class);
});

it('draws no random duplicate with random failures off, or with [succeed]', function (bool $randomFailures, ?Keyword $keyword) {
    config(['services.pixelforge.fake.random_failures' => $randomFailures]);
    Lottery::alwaysWin();

    $kernel = sendScripted('200', $keyword);

    expect(array_column($kernel->requests, 'attempt'))->toBe(['1']);
})->with([
    'random failures off' => [false, null],
    '[succeed]' => [true, Keyword::Succeed],
]);

it('delivers no event of a [lost] generation, or of any with webhooks off, and still runs the lifecycle', function (string $prompt, bool $webhooks) {
    config(['services.pixelforge.fake.webhooks' => $webhooks]);
    $deliveries = WebhookDeliveries::record();

    $created = FakeRows::pixelforge()->createGeneration(new CreateGenerationParams($prompt), (string) Str::uuid());
    FakeQueue::runUntilEmpty();
    $generation = FakeGeneration::query()->findOrFail($created->id);

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->usage['total_tokens'] ?? 0)->toBeGreaterThan(0)
        ->and($generation->toApi()['image_url'])->not->toBeNull()
        ->and((int) $generation->created_at->diffInSeconds($generation->started_at))->toBeBetween(1, 3)
        ->and((int) $generation->started_at?->diffInSeconds($generation->completed_at))->toBeBetween(5, 30)
        ->and($generation->processing_event)->toBeNull()
        ->and($deliveries->all)->toBe([]);
    Queue::assertNotPushed(RetryFakeWebhook::class);
})->with([
    '[lost], with [reorder] and [duplicate]' => ['A lighthouse [lost] [reorder] [duplicate]', true],
    'webhooks off' => ['A lighthouse [reorder] [duplicate]', false],
]);

it('delivers no retry once webhooks are turned off', function () {
    $kernel = sendScripted('500');
    config(['services.pixelforge.fake.webhooks' => false]);

    runWebhookRetries();

    expect($kernel->requests)->toHaveCount(1);
    Queue::assertPushed(RetryFakeWebhook::class, 1);
});

it('settles a generation with no webhook through pixelforge:poll only, and charges it once', function (string $prompt, bool $webhooks) {
    config(['services.pixelforge.fake.webhooks' => $webhooks]);
    $deliveries = WebhookDeliveries::record();

    $generation = submitAndRunQueue($this, $prompt);

    expect($generation->status)->not->toBe(AppStatus::Succeeded)
        ->and(FakeGeneration::query()->sole()->status)->toBe(GenerationStatus::Succeeded)
        ->and($deliveries->all)->toBe([]);

    $this->travel(config()->integer('services.pixelforge.poll.stale_seconds') + 1)->seconds();
    expect(Artisan::call('pixelforge:poll'))->toBe(0);
    $this->travel(1)->hour();
    expect(Artisan::call('pixelforge:poll'))->toBe(0);

    expect($generation->refresh()->status)->toBe(AppStatus::Succeeded)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe(1)
        ->and(WebhookEvent::query()->count())->toBe(0)
        ->and($deliveries->all)->toBe([]);
})->with([
    '[lost]' => ['A lighthouse [lost]', true],
    'webhooks off' => ['A lighthouse', false],
]);

it('applies a retried event whose first attempt answered 500 once, and charges once', function (string $prompt, array $attempts) {
    $deliveries = WebhookDeliveries::record();
    $failed = false;
    Charge::creating(function () use (&$failed): void {
        if (! $failed) {
            $failed = true;

            throw new RuntimeException('The first charge fails.');
        }
    });

    $generation = submitAndRunQueue($this, $prompt);

    $succeeded = array_values(array_filter($deliveries->all, fn (array $delivery) => $delivery['type'] === 'generation.succeeded'));

    expect(array_column($succeeded, 'attempt'))->toBe($attempts)
        ->and(array_column($succeeded, 'status'))->toBe([500, 200])
        ->and(array_unique(array_column($succeeded, 'event_id')))->toHaveCount(1)
        ->and($generation->status)->toBe(AppStatus::Succeeded)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe(1)
        ->and(WebhookEvent::query()->where('event_id', $succeeded[0]['event_id'])->whereNotNull('processed_at')->count())->toBe(1);
})->with([
    'retried after 10 s' => ['A lighthouse', ['1', '2']],
    '[duplicate]: the immediate second delivery applies it' => ['A lighthouse [duplicate]', ['1', '2']],
]);
