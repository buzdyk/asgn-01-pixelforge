<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

/**
 * A recorded example payload of the Pixelforge docs, from tests/Fixtures/pixelforge.
 *
 * @return array<string, mixed>
 */
function pixelforgeFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/Fixtures/pixelforge/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The v1 of a Pixelforge-Signature: hex(HMAC-SHA256("<t>.<payload>", secret)).
 */
function pixelforgeSignature(string $payload, string $secret, int $t): string
{
    return hash_hmac('sha256', $t.'.'.$payload, $secret);
}

/**
 * A Pixelforge-Signature header, t=<t>,v1=<hex>, with t = now() by default.
 */
function pixelforgeSignatureHeader(string $payload, string $secret, ?int $t = null): string
{
    $t ??= now()->getTimestamp();

    return 't='.$t.',v1='.pixelforgeSignature($payload, $secret, $t);
}

/**
 * POST a raw body to the Pixelforge webhook route, from the running test.
 *
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function postPixelforgeWebhook(TestCase $test, string $body, array $headers): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return $test->call('POST', route('webhooks.pixelforge'), server: $server, content: $body);
}
