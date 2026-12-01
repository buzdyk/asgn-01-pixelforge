<?php

use App\Exceptions\Pixelforge\PixelforgeNotConfigured;
use App\Pixelforge\Fake\FakePixelforge;
use App\Pixelforge\HttpPixelforge;
use App\Pixelforge\Pixelforge;

it('binds the http driver', function () {
    config(['services.pixelforge.driver' => 'http', 'services.pixelforge.api_key' => 'pf_test_key']);

    expect(app(Pixelforge::class))->toBeInstanceOf(HttpPixelforge::class);
});

it('names the missing API key variable', function (?string $key) {
    config(['services.pixelforge.driver' => 'http', 'services.pixelforge.api_key' => $key]);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, 'PIXELFORGE_API_KEY is not set.');
})->with([null, '']);

it('binds the fake driver with no API key', function () {
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.api_key' => null,
        'services.pixelforge.webhook_secret' => 'whsec_test',
    ]);

    expect(app(Pixelforge::class))->toBeInstanceOf(FakePixelforge::class);
});

it('names the missing webhook secret of the fake driver', function (?string $secret) {
    config(['services.pixelforge.driver' => 'fake', 'services.pixelforge.webhook_secret' => $secret]);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, 'PIXELFORGE_WEBHOOK_SECRET is not set.');
})->with([null, '']);

it('refuses the fake driver in production', function () {
    app()['env'] = 'production';
    config(['services.pixelforge.driver' => 'fake', 'services.pixelforge.webhook_secret' => 'whsec_test']);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, 'never runs in production');
});

it('binds no other driver', function () {
    config(['services.pixelforge.driver' => 'other', 'services.pixelforge.api_key' => 'pf_test_key']);

    expect(fn () => app(Pixelforge::class))
        ->toThrow(PixelforgeNotConfigured::class, 'PIXELFORGE_DRIVER "other" has no binding.');
});
