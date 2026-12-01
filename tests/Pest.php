<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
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
 * POST a raw body to the Pixelforge webhook route.
 *
 * @param  array<string, string>  $headers
 */
function postPixelforgeWebhook(string $body, array $headers): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', route('webhooks.pixelforge'), server: $server, content: $body);
}
