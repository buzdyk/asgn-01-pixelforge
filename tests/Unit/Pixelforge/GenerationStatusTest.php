<?php

use App\Enums\GenerationStatus as LocalGenerationStatus;
use App\Enums\Pixelforge\GenerationStatus;

$rows = [
    'queued' => [GenerationStatus::Queued, LocalGenerationStatus::Queued],
    'processing' => [GenerationStatus::Processing, LocalGenerationStatus::Processing],
    'succeeded' => [GenerationStatus::Succeeded, LocalGenerationStatus::Succeeded],
    'failed' => [GenerationStatus::Failed, LocalGenerationStatus::Failed],
];

test('a Pixelforge status maps to its local status', function (GenerationStatus $provider, LocalGenerationStatus $local) {
    expect($provider->toLocal())->toBe($local);
})->with($rows);

test('the mapping dataset has a row for each Pixelforge status', function () use ($rows) {
    expect(array_column($rows, 0))->toEqualCanonicalizing(GenerationStatus::cases());
});

test('Size and Quality have one source: the App\Enums enums', function (string $class) {
    expect(enum_exists($class))->toBeFalse();
})->with(['App\Pixelforge\Size', 'App\Pixelforge\Quality']);
