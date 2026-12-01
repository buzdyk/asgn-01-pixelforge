<?php

use App\Pixelforge\Webhooks\SignatureVerifier;

$secret = 'whsec_test_secret';
$now = 1_764_576_000;
$payload = '{"id":"evt_1","type":"generation.succeeded"}';
$sign = fn (int $t, ?string $withSecret = null): string => pixelforgeSignature($payload, $withSecret ?? $secret, $t);

$signatures = [
    'valid' => [fn () => 't='.$now.',v1='.$sign($now), $payload, $secret, true],
    'valid, uppercase hex' => [fn () => 't='.$now.',v1='.strtoupper($sign($now)), $payload, $secret, true],
    'valid, 300 s old' => [fn () => 't='.($now - 300).',v1='.$sign($now - 300), $payload, $secret, true],
    'valid, 300 s ahead' => [fn () => 't='.($now + 300).',v1='.$sign($now + 300), $payload, $secret, true],
    'several v1, the second matches' => [fn () => 't='.$now.',v1='.$sign($now, withSecret: 'whsec_old').',v1='.$sign($now), $payload, $secret, true],
    'several v1, the first matches' => [fn () => 't='.$now.',v1='.$sign($now).',v1='.$sign($now, withSecret: 'whsec_old'), $payload, $secret, true],
    'several v1, none matches' => [fn () => 't='.$now.',v1='.$sign($now, withSecret: 'a').',v1='.$sign($now, withSecret: 'b'), $payload, $secret, false],
    'wrong secret' => [fn () => 't='.$now.',v1='.$sign($now, withSecret: 'whsec_other'), $payload, $secret, false],
    'body changed by one byte' => [fn () => 't='.$now.',v1='.$sign($now), substr($payload, 0, -1).']', $secret, false],
    'signed with another t' => [fn () => 't='.$now.',v1='.$sign($now - 1), $payload, $secret, false],
    '301 s old' => [fn () => 't='.($now - 301).',v1='.$sign($now - 301), $payload, $secret, false],
    '301 s ahead' => [fn () => 't='.($now + 301).',v1='.$sign($now + 301), $payload, $secret, false],
    'empty secret' => [fn () => 't='.$now.',v1='.$sign($now, withSecret: ''), $payload, '', false],
    'empty header' => ['', $payload, $secret, false],
    'junk' => ['junk', $payload, $secret, false],
    'no t' => [fn () => 'v1='.$sign($now), $payload, $secret, false],
    'no v1' => ['t='.$now, $payload, $secret, false],
    'empty v1' => ['t='.$now.',v1=', $payload, $secret, false],
    'v1 not hex' => ['t='.$now.',v1=zz', $payload, $secret, false],
    't not an integer' => [fn () => 't=abc,v1='.$sign($now), $payload, $secret, false],
    't a decimal' => [fn () => 't='.$now.'.0,v1='.$sign($now), $payload, $secret, false],
    't negative' => [fn () => 't=-'.$now.',v1='.$sign($now), $payload, $secret, false],
    't twice' => [fn () => 't='.$now.',t='.$now.',v1='.$sign($now), $payload, $secret, false],
    'a part with no =' => [fn () => 't='.$now.',junk,v1='.$sign($now), $payload, $secret, false],
];

it('verifies a Pixelforge-Signature header', function (string $header, string $payload, string $secret, bool $expected) use ($now) {
    expect((new SignatureVerifier)->verify($header, $payload, $secret, $now))->toBe($expected);
})->with($signatures);
