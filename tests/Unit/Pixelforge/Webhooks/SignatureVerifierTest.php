<?php

use App\Pixelforge\Webhooks\SignatureVerifier;

const SECRET = 'whsec_test_secret';
const NOW = 1_764_576_000;
const PAYLOAD = '{"id":"evt_1","type":"generation.succeeded"}';

function sign(int $t, string $payload = PAYLOAD, string $secret = SECRET): string
{
    return hash_hmac('sha256', $t.'.'.$payload, $secret);
}

dataset('signatures', [
    'valid' => [fn () => 't='.NOW.',v1='.sign(NOW), PAYLOAD, SECRET, true],
    'valid, uppercase hex' => [fn () => 't='.NOW.',v1='.strtoupper(sign(NOW)), PAYLOAD, SECRET, true],
    'valid, 300 s old' => [fn () => 't='.(NOW - 300).',v1='.sign(NOW - 300), PAYLOAD, SECRET, true],
    'valid, 300 s ahead' => [fn () => 't='.(NOW + 300).',v1='.sign(NOW + 300), PAYLOAD, SECRET, true],
    'several v1, the second matches' => [fn () => 't='.NOW.',v1='.sign(NOW, secret: 'whsec_old').',v1='.sign(NOW), PAYLOAD, SECRET, true],
    'several v1, the first matches' => [fn () => 't='.NOW.',v1='.sign(NOW).',v1='.sign(NOW, secret: 'whsec_old'), PAYLOAD, SECRET, true],
    'several v1, none matches' => [fn () => 't='.NOW.',v1='.sign(NOW, secret: 'a').',v1='.sign(NOW, secret: 'b'), PAYLOAD, SECRET, false],
    'wrong secret' => [fn () => 't='.NOW.',v1='.sign(NOW, secret: 'whsec_other'), PAYLOAD, SECRET, false],
    'body changed by one byte' => [fn () => 't='.NOW.',v1='.sign(NOW), substr(PAYLOAD, 0, -1).']', SECRET, false],
    'signed with another t' => [fn () => 't='.NOW.',v1='.sign(NOW - 1), PAYLOAD, SECRET, false],
    '301 s old' => [fn () => 't='.(NOW - 301).',v1='.sign(NOW - 301), PAYLOAD, SECRET, false],
    '301 s ahead' => [fn () => 't='.(NOW + 301).',v1='.sign(NOW + 301), PAYLOAD, SECRET, false],
    'empty secret' => [fn () => 't='.NOW.',v1='.hash_hmac('sha256', NOW.'.'.PAYLOAD, ''), PAYLOAD, '', false],
    'empty header' => ['', PAYLOAD, SECRET, false],
    'junk' => ['junk', PAYLOAD, SECRET, false],
    'no t' => [fn () => 'v1='.sign(NOW), PAYLOAD, SECRET, false],
    'no v1' => ['t='.NOW, PAYLOAD, SECRET, false],
    'empty v1' => ['t='.NOW.',v1=', PAYLOAD, SECRET, false],
    'v1 not hex' => ['t='.NOW.',v1=zz', PAYLOAD, SECRET, false],
    't not an integer' => [fn () => 't=abc,v1='.sign(NOW), PAYLOAD, SECRET, false],
    't a decimal' => [fn () => 't='.NOW.'.0,v1='.sign(NOW), PAYLOAD, SECRET, false],
    't negative' => [fn () => 't=-'.NOW.',v1='.sign(NOW), PAYLOAD, SECRET, false],
    't twice' => [fn () => 't='.NOW.',t='.NOW.',v1='.sign(NOW), PAYLOAD, SECRET, false],
    'a part with no =' => [fn () => 't='.NOW.',junk,v1='.sign(NOW), PAYLOAD, SECRET, false],
]);

it('verifies a Pixelforge-Signature header', function (string $header, string $payload, string $secret, bool $expected) {
    expect((new SignatureVerifier)->verify($header, $payload, $secret, NOW))->toBe($expected);
})->with('signatures');
