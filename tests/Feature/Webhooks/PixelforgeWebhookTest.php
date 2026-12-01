<?php

use App\Enums\GenerationStatus;
use App\Enums\Pixelforge\Webhooks\EventOutcome;
use App\Exceptions\Pricing\InvalidRateException;
use App\Http\Middleware\VerifyPixelforgeSignature;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Pixelforge\Webhooks\EventProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

const WEBHOOK_SECRET = 'whsec_feature_test_secret';

const WEBHOOK_PIXELFORGE_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

/**
 * The raw body of a Pixelforge event of the given type, in the shape of the Pixelforge docs.
 *
 * @param  array<string, mixed>|string|null  $object  data.object; the succeeded fixture by default
 */
function webhookEventBody(string $type = 'generation.succeeded', array|string|null $object = null, string $id = 'evt_123'): string
{
    return json_encode([
        'id' => $id,
        'object' => 'event',
        'type' => $type,
        'created_at' => '2026-11-04T14:03:29Z',
        'data' => ['object' => $object ?? pixelforgeFixture('generation-succeeded')],
    ], JSON_THROW_ON_ERROR);
}

/**
 * The generation of a fixture as Pixelforge reports it for the local row of $localId.
 *
 * @param  array<string, mixed>  $overrides  top-level fields of the generation object
 * @return array<string, mixed>
 */
function webhookGeneration(string $fixture, ?string $localId, array $overrides = []): array
{
    $data = pixelforgeFixture($fixture);
    $data['metadata'] = $localId === null ? [] : ['local_id' => $localId];

    return array_replace($data, $overrides);
}

/**
 * POST a body with a valid signature.
 *
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function postSignedWebhook(TestCase $test, string $body, array $headers = []): TestResponse
{
    return postPixelforgeWebhook($test, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET)] + $headers);
}

/**
 * The log lines written from now on, with the real logger.
 *
 * @return Closure(): list<array{level: string, message: string, context: array<string, mixed>}>
 */
function captureWebhookLogs(): Closure
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });

    return function () use (&$logged): array {
        return $logged;
    };
}

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => WEBHOOK_SECRET]);
    $this->travelTo(now()->setTimestamp(1_764_576_000));
});

it('passes a valid signature to the controller', function () {
    $body = webhookEventBody();

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET)])
        ->assertOk();
});

it('accepts a header with several v1 when one matches', function () {
    $body = webhookEventBody();
    $t = now()->getTimestamp();
    $other = pixelforgeSignature($body, 'whsec_rotated', $t);

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET).',v1='.$other])
        ->assertOk();
    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => 't='.$t.',v1='.$other.',v1='.pixelforgeSignature($body, WEBHOOK_SECRET, $t)])
        ->assertOk();
});

it('rejects a request with no signature header', function () {
    $log = Log::spy();

    postPixelforgeWebhook($this, webhookEventBody(), ['Pixelforge-Event-Id' => 'evt_123'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');

    $log->shouldHaveReceived('warning')
        ->with('Pixelforge webhook rejected: invalid signature.', ['event_id' => 'evt_123'])
        ->once();
});

it('rejects a malformed signature header', function (string $header) {
    $log = Log::spy();

    postPixelforgeWebhook($this, webhookEventBody(), ['Pixelforge-Signature' => $header, 'Pixelforge-Event-Id' => 'evt_123'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');

    $log->shouldHaveReceived('warning')
        ->with('Pixelforge webhook rejected: invalid signature.', ['event_id' => 'evt_123'])
        ->once();
})->with([
    'no t' => ['v1=abcdef'],
    'no v1' => ['t=1764576000'],
    't not an integer' => ['t=soon,v1=abcdef'],
    'junk' => ['junk'],
]);

it('rejects a wrong secret', function () {
    $body = webhookEventBody();

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, 'whsec_other')])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a body changed by one byte', function () {
    $body = webhookEventBody();

    postPixelforgeWebhook($this, $body.' ', ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET)])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a signature more than 300 s from now', function (int $offset, int $status) {
    $body = webhookEventBody();
    $header = pixelforgeSignatureHeader($body, WEBHOOK_SECRET);

    $this->travel($offset)->seconds();

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => $header])
        ->assertStatus($status);
})->with([
    '300 s old' => [300, 200],
    '301 s old' => [301, 400],
    '300 s ahead' => [-300, 200],
    '301 s ahead' => [-301, 400],
]);

it('never echoes the header, the expected HMAC or the secret on a 400', function () {
    $log = Log::spy();
    $body = webhookEventBody();
    $header = pixelforgeSignatureHeader($body, 'whsec_other');
    $expected = pixelforgeSignature($body, WEBHOOK_SECRET, now()->getTimestamp());

    $response = postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => $header]);

    $response->assertStatus(400);
    expect($response->getContent())->not->toContain($header);
    expect($response->getContent())->not->toContain($expected);
    expect($response->getContent())->not->toContain(WEBHOOK_SECRET);
    $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($header, $expected) {
        $logged = $message.json_encode($context);

        return ! str_contains($logged, $header)
            && ! str_contains($logged, $expected)
            && ! str_contains($logged, WEBHOOK_SECRET);
    })->once();
});

it('answers 500 and logs the config key when the secret is empty', function (?string $secret) {
    config(['services.pixelforge.webhook_secret' => $secret]);
    $log = Log::spy();
    $body = webhookEventBody('ping');

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, '')])
        ->assertStatus(500);

    $log->shouldHaveReceived('error')
        ->withArgs(fn (string $message) => str_contains($message, 'services.pixelforge.webhook_secret'))
        ->once();
})->with([
    'empty string' => [''],
    'null' => [null],
]);

it('answers 200 to a verified ping with no write and no dispatch', function () {
    Queue::fake();
    Bus::fake();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $body = webhookEventBody('ping');

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET), 'Pixelforge-Event-Type' => 'ping'])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
});

it('answers 200 with no write to a body with no type and a Pixelforge-Event-Type header', function () {
    Queue::fake();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $body = '{}';

    postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET), 'Pixelforge-Event-Type' => 'ping'])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
});

it('answers 400 with no write to a body with no string id or no type', function (array $event) {
    $body = json_encode($event, JSON_THROW_ON_ERROR);

    postSignedWebhook($this, $body, ['Pixelforge-Event-Id' => 'evt_header'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid event.');

    expect(WebhookEvent::query()->count())->toBe(0);
})->with([
    'no id' => [['object' => 'event', 'type' => 'generation.succeeded', 'data' => ['object' => ['id' => 'gen_1']]]],
    'an integer id' => [['id' => 123, 'object' => 'event', 'type' => 'generation.succeeded', 'data' => ['object' => ['id' => 'gen_1']]]],
    'no type in the body or the header' => [['id' => 'evt_123', 'object' => 'event', 'data' => ['object' => ['id' => 'gen_1']]]],
]);

it('stores the event and applies a known generation in one transaction', function (string $type, string $fixture, array $overrides, GenerationStatus $status) {
    $generation = Generation::factory()->create();
    $body = webhookEventBody($type, webhookGeneration($fixture, $generation->id, $overrides));

    postSignedWebhook($this, $body)->assertOk()->assertContent('OK');

    $event = WebhookEvent::query()->sole();
    expect($event->event_id)->toBe('evt_123')
        ->and($event->type)->toBe($type)
        ->and($event->pixelforge_id)->toBe(WEBHOOK_PIXELFORGE_ID)
        ->and($event->payload)->toEqual(json_decode($body, true))
        ->and($event->received_at->toIso8601String())->toBe(now()->toIso8601String())
        ->and($event->processed_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($generation->fresh()?->status)->toBe($status)
        ->and($generation->fresh()?->pixelforge_id)->toBe(WEBHOOK_PIXELFORGE_ID)
        ->and(Charge::query()->count())->toBe($status === GenerationStatus::Succeeded ? 1 : 0);
})->with([
    'processing' => ['generation.processing', 'generation-queued', ['status' => 'processing', 'started_at' => '2026-11-04T14:03:13Z'], GenerationStatus::Processing],
    'succeeded' => ['generation.succeeded', 'generation-succeeded', [], GenerationStatus::Succeeded],
    'failed' => ['generation.failed', 'generation-failed', [], GenerationStatus::Failed],
]);

it('stores the payload as sent, with an empty JSON object kept an object', function () {
    $body = webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', null, ['metadata' => new stdClass]));

    postSignedWebhook($this, $body)->assertOk();

    // jsonb drops the whitespace and the key order of the body: compare decoded, with objects kept.
    $payload = DB::table('webhook_events')->value('payload');
    expect($payload)->toBeString()
        ->and(json_decode($payload))->toEqual(json_decode($body))
        ->and(json_decode($payload)->data->object->metadata)->toEqual(new stdClass);
});

it('stores an event of an unknown generation with no processed_at and logs a warning', function (Closure $localId) {
    $other = Generation::factory()->queued()->create(['pixelforge_id' => 'gen_other']);
    $before = $other->fresh()?->getAttributes();
    $log = Log::spy();

    postSignedWebhook($this, webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $localId($other))))
        ->assertOk();

    $event = WebhookEvent::query()->sole();
    expect($event->pixelforge_id)->toBe(WEBHOOK_PIXELFORGE_ID)
        ->and($event->processed_at)->toBeNull()
        ->and($other->fresh()?->getAttributes())->toBe($before)
        ->and(Charge::query()->count())->toBe(0);
    $log->shouldHaveReceived('warning')
        ->with('Pixelforge webhook: the event is for an unknown generation.', ['event_id' => 'evt_123', 'pixelforge_id' => WEBHOOK_PIXELFORGE_ID])
        ->once();
})->with([
    'no local row' => [fn (Generation $other): ?string => null],
    'a row that follows another Pixelforge id' => [fn (Generation $other): string => $other->id],
]);

it('stores an event of any other type with no processed_at and applies nothing', function (array $object, ?string $pixelforgeId) {
    $generation = Generation::factory()->create();
    $before = $generation->fresh()?->getAttributes();
    $log = Log::spy();

    postSignedWebhook($this, webhookEventBody('generation.archived', $object))->assertOk();

    $event = WebhookEvent::query()->sole();
    expect($event->type)->toBe('generation.archived')
        ->and($event->pixelforge_id)->toBe($pixelforgeId)
        ->and($event->processed_at)->toBeNull()
        ->and($generation->fresh()?->getAttributes())->toBe($before);
    $log->shouldHaveReceived('info')
        ->with('Pixelforge webhook: an event of an unknown type is stored and not applied.', ['event_id' => 'evt_123', 'type' => 'generation.archived'])
        ->once();
})->with([
    'a generation' => [fn () => pixelforgeFixture('generation-succeeded'), WEBHOOK_PIXELFORGE_ID],
    'an object with no string id' => [['id' => 42], null],
]);

it('answers 500, rolls back and logs the event_id when processing throws', function (Closure $object, string $exception) {
    $generation = Generation::factory()->queued()->create(['pixelforge_id' => null]);
    $before = $generation->fresh()?->getAttributes();
    $logs = captureWebhookLogs();

    postSignedWebhook($this, webhookEventBody('generation.succeeded', $object($generation->id)))
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8');

    $logged = $logs();

    expect(WebhookEvent::query()->count())->toBe(0)
        ->and(Charge::query()->count())->toBe(0)
        ->and($generation->fresh()?->getAttributes())->toBe($before)
        ->and($logged)->toHaveCount(1)
        ->and($logged[0]['level'])->toBe('error')
        ->and($logged[0]['context']['event_id'])->toBe('evt_123')
        ->and($logged[0]['context']['exception'])->toBe($exception);
})->with([
    'data.object is not an object' => [fn (string $id): string => 'gen_1', UnexpectedValueException::class],
    'data.object misses a field' => [fn (string $id): array => ['id' => WEBHOOK_PIXELFORGE_ID], UnexpectedValueException::class],
    'a succeeded generation with no usage' => [fn (string $id): array => webhookGeneration('generation-succeeded', $id, ['usage' => null]), InvalidArgumentException::class],
    'a bad rate' => [fn (string $id): array => webhookGeneration('generation-succeeded', $id, ['rates' => ['input_text_tokens' => 'five', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50']]), InvalidRateException::class],
]);

it('stores one event row and one charge for one event sent twice', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);
    $body = webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $generation->id));

    postSignedWebhook($this, $body)->assertOk();
    postSignedWebhook($this, $body)->assertOk()->assertContent('OK');

    expect(WebhookEvent::query()->count())->toBe(1)
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1)
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);
});

it('does not apply an event_id already stored, even when its first delivery was not applied', function () {
    $body = webhookEventBody('generation.processing', webhookGeneration('generation-queued', null, ['status' => 'processing']));

    postSignedWebhook($this, $body)->assertOk();
    $generation = Generation::factory()->queued()->create(['pixelforge_id' => WEBHOOK_PIXELFORGE_ID]);
    postSignedWebhook($this, $body)->assertOk();

    expect(WebhookEvent::query()->sole()->processed_at)->toBeNull()
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
});

it('keeps a succeeded generation succeeded when processing comes after it', function () {
    $generation = Generation::factory()->create();

    postSignedWebhook($this, webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $generation->id), 'evt_succeeded'))
        ->assertOk();
    postSignedWebhook($this, webhookEventBody('generation.processing', webhookGeneration('generation-queued', $generation->id, ['status' => 'processing']), 'evt_processing'))
        ->assertOk();

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1)
        ->and(WebhookEvent::query()->whereNotNull('processed_at')->count())->toBe(2);
});

it('rolls back the event row when apply throws, so the next delivery applies it', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);
    $before = $generation->fresh()?->getAttributes();
    $body = webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $generation->id));
    $failed = false;
    // Fails apply once, after it inserted the charge and before it saves the generation.
    DB::beforeExecuting(function (string $query) use (&$failed) {
        if (! $failed && str_starts_with($query, 'update "generations"')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    postSignedWebhook($this, $body)->assertStatus(500);

    expect(WebhookEvent::query()->count())->toBe(0)
        ->and(Charge::query()->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(0)
        ->and($generation->fresh()?->getAttributes())->toBe($before);

    postSignedWebhook($this, $body)->assertOk();

    expect(WebhookEvent::query()->sole()->processed_at)->not->toBeNull()
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1)
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded);
});

it('applies one of two deliveries of one event that race, and answers 200 to both', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);
    $body = webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $generation->id));
    $other = null;
    // The other delivery stores and applies the event right before this one inserts its row.
    DB::beforeExecuting(function (string $query) use (&$other, $body) {
        if ($other === null && str_starts_with($query, 'insert into "webhook_events"')) {
            $other = false;
            $other = app(EventProcessor::class)->process('evt_123', 'generation.succeeded', $body);
        }
    });

    postSignedWebhook($this, $body)->assertOk()->assertContent('OK');

    expect($other)->toBe(EventOutcome::Applied)
        ->and(WebhookEvent::query()->count())->toBe(1)
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1);
});

it('logs no payload, no prompt and no secret', function () {
    $generation = Generation::factory()->create();
    $logs = captureWebhookLogs();
    $prompt = pixelforgeFixture('generation-succeeded')['prompt'];

    postSignedWebhook($this, webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', null), 'evt_unknown'));
    postSignedWebhook($this, webhookEventBody('generation.archived', null, 'evt_type'));
    postSignedWebhook($this, webhookEventBody('generation.succeeded', webhookGeneration('generation-succeeded', $generation->id, ['usage' => null]), 'evt_error'))
        ->assertStatus(500);
    DB::beforeExecuting(function (string $query) {
        if (str_starts_with($query, 'insert into "webhook_events"')) {
            throw new QueryException('pgsql', $query, ['evt_db', 'generation.succeeded', 'A lighthouse on a cliff at dawn'], new PDOException('SQLSTATE[08006]'));
        }
    });
    postSignedWebhook($this, webhookEventBody('generation.succeeded', null, 'evt_db'))->assertStatus(500);

    expect($logs())->toHaveCount(4);
    foreach ($logs() as $line) {
        $text = $line['message'].json_encode($line['context']);
        expect($text)->not->toContain($prompt)
            ->and($text)->not->toContain('A lighthouse')
            ->and($text)->not->toContain('image_url')
            ->and($text)->not->toContain(WEBHOOK_SECRET);
    }
});

it('takes a webhook with no CSRF token, no session and no user', function () {
    $body = webhookEventBody('ping');

    $response = postPixelforgeWebhook($this, $body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, WEBHOOK_SECRET)]);

    $response->assertOk()->assertCookieMissing(config('session.cookie'));
    $this->assertGuest();
    expect($response->headers->getCookies())->toBe([]);
});

it('registers the route outside the web group, with only the signature middleware', function () {
    $route = Route::getRoutes()->getByName('webhooks.pixelforge');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toContain('POST')
        ->and($route->gatherMiddleware())->toBe([VerifyPixelforgeSignature::class]);
});
