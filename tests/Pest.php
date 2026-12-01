<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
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
 * The env keys that the PHP source reads with env().
 *
 * @return list<string>
 */
function keysRead(string $php): array
{
    // A commented-out line reads nothing, so it needs no key.
    preg_match_all("/^(?!\s*\/\/).*?\benv\(\s*'([A-Z0-9_]+)'/m", $php, $matches);

    return $matches[1];
}

/**
 * Each env key that a file of config/ reads, once.
 *
 * @return list<string>
 */
function keysReadByConfig(): array
{
    $keys = [];
    foreach (Finder::create()->files()->in(config_path())->name('*.php') as $file) {
        $keys = [...$keys, ...keysRead($file->getContents())];
    }

    return array_values(array_unique($keys));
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
