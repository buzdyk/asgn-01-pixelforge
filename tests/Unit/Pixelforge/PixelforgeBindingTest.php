<?php

use App\Pixelforge\HttpPixelforge;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\PixelforgeNotConfigured;

it('binds the http driver', function () {
    config(['services.pixelforge.driver' => 'http', 'services.pixelforge.api_key' => 'pf_test_key']);

    expect(app(Pixelforge::class))->toBeInstanceOf(HttpPixelforge::class);
});

it('names the missing API key variable', function (?string $key) {
    config(['services.pixelforge.driver' => 'http', 'services.pixelforge.api_key' => $key]);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, 'PIXELFORGE_API_KEY is not set.');
})->with([null, '']);

it('binds no driver other than http yet', function (string $driver) {
    config(['services.pixelforge.driver' => $driver, 'services.pixelforge.api_key' => 'pf_test_key']);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, "PIXELFORGE_DRIVER \"{$driver}\" has no binding.");
})->with(['fake', 'other']);
