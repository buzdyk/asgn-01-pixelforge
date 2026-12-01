<?php

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

test('each key that config reads is in env example', function () {
    $example = File::get(base_path('.env.example'));

    $keys = [];
    foreach (Finder::create()->files()->in(config_path())->name('*.php') as $file) {
        $keys = [...$keys, ...keysRead($file->getContents())];
    }

    expect($keys)->not->toBeEmpty();
    foreach (array_unique($keys) as $key) {
        // A commented line lists an optional key whose default fits the app.
        expect($example)->toMatch("/^(# )?{$key}=/m", "{$key} is not in .env.example");
    }
});

test('a commented out env call reads no key', function () {
    $php = "'url' => env('DB_URL'),\n// 'encrypt' => env('DB_ENCRYPT', 'yes'),\n'path' => env(\n    'SESSION_PATH',\n),";

    expect(keysRead($php))->toBe(['DB_URL', 'SESSION_PATH']);
});

test('only config calls env', function () {
    $files = Finder::create()->files()->name('*.php')
        ->in(array_map(base_path(...), ['app', 'bootstrap', 'database', 'resources', 'routes']))
        ->exclude('cache');

    foreach ($files as $file) {
        $this->assertDoesNotMatchRegularExpression('/(?<![\w>:$])env\(/', $file->getContents(), "{$file->getRelativePathname()} calls env()");
    }
});

test('pixelforge config from env example', function () {
    $values = Dotenv::parse(File::get(base_path('.env.example')));
    $keys = ['PIXELFORGE_DRIVER', 'PIXELFORGE_BASE_URL', 'PIXELFORGE_API_KEY', 'PIXELFORGE_WEBHOOK_SECRET'];
    $saved = array_map(fn (string $key) => $_SERVER[$key] ?? null, array_combine($keys, $keys));

    try {
        foreach ($keys as $key) {
            $_SERVER[$key] = $values[$key];
        }
        $config = (require config_path('services.php'))['pixelforge'];
    } finally {
        foreach ($saved as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
    }

    expect($config)->toBe([
        'driver' => 'fake',
        'base_url' => 'https://pixelforge.promptedit.dev/v1',
        'api_key' => '',
        'webhook_secret' => '',
        'connect_timeout' => 5,
        'timeout' => 15,
        'pricing_ttl' => 3600,
        'fake' => [
            'random_failures' => false,
            'webhooks' => true,
            'rate_per_minute' => 60,
            'daily_limit' => 500,
            'reject_key' => false,
        ],
        'retry' => [
            'max_attempts' => 5,
            'base_seconds' => 5,
            'cap_seconds' => 120,
            'max_retry_after_seconds' => 600,
        ],
        'slot_wait' => [
            'limit' => 3,
            'max_seconds' => 600,
        ],
        'poll' => [
            'every_seconds' => 60,
            'stale_seconds' => 60,
            'dead_pending_seconds' => 660,
            'batch' => 10,
            'give_up_seconds' => 600,
            'max_backoff_seconds' => 3600,
        ],
    ]);
});

test('the pixelforge key line of each env example is empty', function (string $path) {
    // The local key lives in .devcontainer/.env, which is gitignored; no key goes into git.
    $values = Dotenv::parse(File::get(base_path($path)));

    expect($values)->toHaveKey('PIXELFORGE_API_KEY')
        ->and($values['PIXELFORGE_API_KEY'])->toBe('');
})->with(['.env.example', '.devcontainer/.env.example']);

test('tests use the fake pixelforge driver', function () {
    expect(config('services.pixelforge.driver'))->toBe('fake');
});

/** @return list<string> */
function keysRead(string $php): array
{
    // A commented-out line reads nothing, so it needs no key.
    preg_match_all("/^(?!\s*\/\/).*?\benv\(\s*'([A-Z0-9_]+)'/m", $php, $matches);

    return $matches[1];
}
