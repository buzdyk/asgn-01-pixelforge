<?php

use App\Pixelforge\Webhooks\EventType;

it('resolves the event type from the body, else the header', function (mixed $bodyType, mixed $headerType, ?string $expected) {
    expect(EventType::resolve($bodyType, $headerType))->toBe($expected);
})->with([
    'body type ping' => ['ping', null, 'ping'],
    'body type wins over the header' => ['generation.succeeded', 'ping', 'generation.succeeded'],
    'header only, ping' => [null, 'ping', 'ping'],
    'body type null, header ping' => [json_decode('{"type": null}', true)['type'], 'ping', 'ping'],
    'body type not a string, header ping' => [['ping'], 'ping', 'ping'],
    'neither' => [null, null, null],
]);
