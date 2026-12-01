<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $directory = sys_get_temp_dir().'/pixelforge-secret-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    app()->useEnvironmentPath($directory);
});

afterEach(fn () => File::deleteDirectory(app()->environmentPath()));

it('writes a random secret when the env file has none, and never prints it', function (string $env) {
    File::put(app()->environmentFilePath(), $env);

    expect(Artisan::call('pixelforge:webhook-secret'))->toBe(0)
        ->and(Artisan::output())->not->toContain('whsec_');

    $written = File::get(app()->environmentFilePath());
    expect($written)->toMatch('/^PIXELFORGE_WEBHOOK_SECRET=whsec_[0-9a-f]{64}$/m')
        ->and(substr_count($written, 'PIXELFORGE_WEBHOOK_SECRET='))->toBe(1)
        ->and($written)->toContain("APP_NAME=Laravel\n")
        ->and($written)->toContain("PIXELFORGE_DRIVER=fake\n");
})->with([
    'empty' => ["APP_NAME=Laravel\nPIXELFORGE_WEBHOOK_SECRET=\nPIXELFORGE_DRIVER=fake\n"],
    'empty quotes' => ["APP_NAME=Laravel\nPIXELFORGE_WEBHOOK_SECRET=\"\"\nPIXELFORGE_DRIVER=fake\n"],
    'missing' => ["APP_NAME=Laravel\nPIXELFORGE_DRIVER=fake"],
]);

it('writes a new secret on each fresh env file', function () {
    $secrets = [];
    foreach ([1, 2] as $run) {
        File::put(app()->environmentFilePath(), "PIXELFORGE_WEBHOOK_SECRET=\n");
        Artisan::call('pixelforge:webhook-secret');
        $secrets[] = File::get(app()->environmentFilePath());
    }

    expect($secrets[0])->not->toBe($secrets[1]);
});

it('leaves a set secret as it is', function () {
    $env = "APP_NAME=Laravel\nPIXELFORGE_WEBHOOK_SECRET=whsec_real\n";
    File::put(app()->environmentFilePath(), $env);

    expect(Artisan::call('pixelforge:webhook-secret'))->toBe(0)
        ->and(Artisan::output())->not->toContain('whsec_real')
        ->and(File::get(app()->environmentFilePath()))->toBe($env);
});

it('fails with no env file', function () {
    expect(Artisan::call('pixelforge:webhook-secret'))->toBe(1);
});

it('runs in composer setup right after the copy of the env file', function () {
    $setup = json_decode(File::get(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR)['scripts']['setup'];

    expect(array_slice($setup, 1, 2))->toBe([
        "@php -r \"file_exists('.env') || copy('.env.example', '.env');\"",
        '@php artisan pixelforge:webhook-secret',
    ]);
});
