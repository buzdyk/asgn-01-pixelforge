<?php

use App\Http\Middleware\VerifyPixelforgeSignature;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

const WEBHOOK_SECRET = 'whsec_feature_test_secret';

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => WEBHOOK_SECRET]);
    $this->travelTo(now()->setTimestamp(1_764_576_000));
});

/**
 * @param  array<string, string>  $headers
 */
function postWebhook(string $body, array $headers): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', route('webhooks.pixelforge'), server: $server, content: $body);
}

function signedHeader(string $body, ?int $t = null, string $secret = WEBHOOK_SECRET): string
{
    $t ??= now()->getTimestamp();

    return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret);
}

function eventBody(string $type = 'generation.succeeded'): string
{
    return json_encode(['id' => 'evt_123', 'type' => $type, 'data' => ['object' => ['id' => 'gen_1']]], JSON_THROW_ON_ERROR);
}

function recordQueries(): void
{
    DB::flushQueryLog();
    DB::enableQueryLog();
}

it('passes a valid signature to the controller', function () {
    $body = eventBody();

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body)])
        ->assertOk();
});

it('accepts a header with several v1 when one matches', function () {
    $body = eventBody();
    $t = now()->getTimestamp();
    $other = hash_hmac('sha256', $t.'.'.$body, 'whsec_rotated');

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body).',v1='.$other])
        ->assertOk();
    postWebhook($body, ['Pixelforge-Signature' => 't='.$t.',v1='.$other.','.explode(',', signedHeader($body))[1]])
        ->assertOk();
});

it('rejects a request with no signature header', function () {
    Log::spy();

    postWebhook(eventBody(), ['Pixelforge-Event-Id' => 'evt_123'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');

    Log::shouldHaveReceived('warning')
        ->with('Pixelforge webhook rejected: invalid signature.', ['event_id' => 'evt_123'])
        ->once();
});

it('rejects a malformed signature header', function (string $header) {
    Log::spy();

    postWebhook(eventBody(), ['Pixelforge-Signature' => $header, 'Pixelforge-Event-Id' => 'evt_123'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');

    Log::shouldHaveReceived('warning')
        ->with('Pixelforge webhook rejected: invalid signature.', ['event_id' => 'evt_123'])
        ->once();
})->with([
    'no t' => ['v1=abcdef'],
    'no v1' => ['t=1764576000'],
    't not an integer' => ['t=soon,v1=abcdef'],
    'junk' => ['junk'],
]);

it('rejects a wrong secret', function () {
    $body = eventBody();

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body, secret: 'whsec_other')])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a body changed by one byte', function () {
    $body = eventBody();

    postWebhook($body.' ', ['Pixelforge-Signature' => signedHeader($body)])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a signature more than 300 s from now', function (int $offset, int $status) {
    $body = eventBody();
    $header = signedHeader($body);

    $this->travel($offset)->seconds();

    postWebhook($body, ['Pixelforge-Signature' => $header])
        ->assertStatus($status);
})->with([
    '300 s old' => [300, 200],
    '301 s old' => [301, 400],
    '300 s ahead' => [-300, 200],
    '301 s ahead' => [-301, 400],
]);

it('never echoes the header, the expected HMAC or the secret on a 400', function () {
    Log::spy();
    $body = eventBody();
    $header = signedHeader($body, secret: 'whsec_other');
    $expected = hash_hmac('sha256', now()->getTimestamp().'.'.$body, WEBHOOK_SECRET);

    $response = postWebhook($body, ['Pixelforge-Signature' => $header]);

    $response->assertStatus(400);
    expect($response->getContent())
        ->not->toContain($header)
        ->not->toContain($expected)
        ->not->toContain(WEBHOOK_SECRET);
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($header, $expected) {
        $logged = $message.json_encode($context);

        return ! str_contains($logged, $header)
            && ! str_contains($logged, $expected)
            && ! str_contains($logged, WEBHOOK_SECRET);
    })->once();
});

it('answers 500 and logs the config key when the secret is empty', function (?string $secret) {
    config(['services.pixelforge.webhook_secret' => $secret]);
    Log::spy();
    $body = eventBody('ping');

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body, secret: '')])
        ->assertStatus(500);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message) => str_contains($message, 'services.pixelforge.webhook_secret'))
        ->once();
})->with([
    'empty string' => [''],
    'null' => [null],
]);

it('answers 200 to a verified ping with no write and no dispatch', function () {
    Queue::fake();
    Bus::fake();
    recordQueries();
    $body = eventBody('ping');

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body), 'Pixelforge-Event-Type' => 'ping'])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
});

it('answers 200 with no write to a body with no type and a Pixelforge-Event-Type header', function () {
    Queue::fake();
    recordQueries();
    $body = '{}';

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body), 'Pixelforge-Event-Type' => 'ping'])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
});

it('answers 200 to any other verified event with no write', function () {
    Queue::fake();
    recordQueries();
    $body = eventBody('generation.succeeded');

    postWebhook($body, ['Pixelforge-Signature' => signedHeader($body)])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
});

it('takes a webhook with no CSRF token, no session and no user', function () {
    $body = eventBody('ping');

    $response = postWebhook($body, ['Pixelforge-Signature' => signedHeader($body)]);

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
