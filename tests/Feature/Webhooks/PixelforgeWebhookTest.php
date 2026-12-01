<?php

use App\Http\Middleware\VerifyPixelforgeSignature;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->secret = 'whsec_feature_test_secret';
    $this->eventBody = fn (string $type = 'generation.succeeded'): string => json_encode(
        ['id' => 'evt_123', 'type' => $type, 'data' => ['object' => ['id' => 'gen_1']]],
        JSON_THROW_ON_ERROR,
    );

    config(['services.pixelforge.webhook_secret' => $this->secret]);
    $this->travelTo(now()->setTimestamp(1_764_576_000));
});

it('passes a valid signature to the controller', function () {
    $body = ($this->eventBody)();

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret)])
        ->assertOk();
});

it('accepts a header with several v1 when one matches', function () {
    $body = ($this->eventBody)();
    $t = now()->getTimestamp();
    $other = pixelforgeSignature($body, 'whsec_rotated', $t);

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret).',v1='.$other])
        ->assertOk();
    postPixelforgeWebhook($body, ['Pixelforge-Signature' => 't='.$t.',v1='.$other.',v1='.pixelforgeSignature($body, $this->secret, $t)])
        ->assertOk();
});

it('rejects a request with no signature header', function () {
    Log::spy();

    postPixelforgeWebhook(($this->eventBody)(), ['Pixelforge-Event-Id' => 'evt_123'])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');

    Log::shouldHaveReceived('warning')
        ->with('Pixelforge webhook rejected: invalid signature.', ['event_id' => 'evt_123'])
        ->once();
});

it('rejects a malformed signature header', function (string $header) {
    Log::spy();

    postPixelforgeWebhook(($this->eventBody)(), ['Pixelforge-Signature' => $header, 'Pixelforge-Event-Id' => 'evt_123'])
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
    $body = ($this->eventBody)();

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, 'whsec_other')])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a body changed by one byte', function () {
    $body = ($this->eventBody)();

    postPixelforgeWebhook($body.' ', ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret)])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertContent('Invalid signature.');
});

it('rejects a signature more than 300 s from now', function (int $offset, int $status) {
    $body = ($this->eventBody)();
    $header = pixelforgeSignatureHeader($body, $this->secret);

    $this->travel($offset)->seconds();

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => $header])
        ->assertStatus($status);
})->with([
    '300 s old' => [300, 200],
    '301 s old' => [301, 400],
    '300 s ahead' => [-300, 200],
    '301 s ahead' => [-301, 400],
]);

it('never echoes the header, the expected HMAC or the secret on a 400', function () {
    Log::spy();
    $body = ($this->eventBody)();
    $header = pixelforgeSignatureHeader($body, 'whsec_other');
    $expected = pixelforgeSignature($body, $this->secret, now()->getTimestamp());

    $response = postPixelforgeWebhook($body, ['Pixelforge-Signature' => $header]);

    $response->assertStatus(400);
    expect($response->getContent())
        ->not->toContain($header)
        ->not->toContain($expected)
        ->not->toContain($this->secret);
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($header, $expected) {
        $logged = $message.json_encode($context);

        return ! str_contains($logged, $header)
            && ! str_contains($logged, $expected)
            && ! str_contains($logged, $this->secret);
    })->once();
});

it('answers 500 and logs the config key when the secret is empty', function (?string $secret) {
    config(['services.pixelforge.webhook_secret' => $secret]);
    Log::spy();
    $body = ($this->eventBody)('ping');

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, '')])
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
    DB::flushQueryLog();
    DB::enableQueryLog();
    $body = ($this->eventBody)('ping');

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret), 'Pixelforge-Event-Type' => 'ping'])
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

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret), 'Pixelforge-Event-Type' => 'ping'])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
});

it('answers 200 to any other verified event with no write', function () {
    Queue::fake();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $body = ($this->eventBody)('generation.succeeded');

    postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret)])
        ->assertOk();

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertNothingPushed();
});

it('takes a webhook with no CSRF token, no session and no user', function () {
    $body = ($this->eventBody)('ping');

    $response = postPixelforgeWebhook($body, ['Pixelforge-Signature' => pixelforgeSignatureHeader($body, $this->secret)]);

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
