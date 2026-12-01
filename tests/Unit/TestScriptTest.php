<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs scripts/test in a scratch directory. A fake `php` on PATH logs each call under its file
// name and fails when the scratch directory has a file fail-<artisan command>.

const TEST_SCRIPT_FAKE_PHP = <<<'SH'
    #!/bin/sh
    echo "$(basename "$0") $*" >>"$TEST_SCRIPT_CALLS"
    if [ -e "$TEST_SCRIPT_DIR/fail-$2" ]; then echo "php $2: failed" >&2; exit 1; fi
    SH;

/**
 * A scratch directory with a copy of scripts/test, the fake php in bin/ and a copy of it,
 * composer-php, that is not on PATH.
 */
function testScriptScratch(): string
{
    $dir = sys_get_temp_dir().'/test-script-test-'.bin2hex(random_bytes(6));
    $root = dirname(__DIR__, 2);

    mkdir("{$dir}/scripts", 0777, true);
    mkdir("{$dir}/bin");
    copy("{$root}/scripts/test", "{$dir}/scripts/test");
    // Keep the mode of the checkout: the test runs the script by its path.
    chmod("{$dir}/scripts/test", fileperms("{$root}/scripts/test") & 0777);
    file_put_contents("{$dir}/bin/php", TEST_SCRIPT_FAKE_PHP);
    chmod("{$dir}/bin/php", 0755);
    file_put_contents("{$dir}/composer-php", TEST_SCRIPT_FAKE_PHP);
    chmod("{$dir}/composer-php", 0755);

    return $dir;
}

/**
 * @param  list<string>  $args
 * @return array{Process, list<string>}
 */
function runTestScript(array $args = [], bool $failConfigClear = false, bool $phpBinary = false): array
{
    $dir = testScriptScratch();
    if ($failConfigClear) {
        touch("{$dir}/fail-config:clear");
    }

    try {
        $process = new Process(["{$dir}/scripts/test", ...$args], $dir, [
            'PATH' => "{$dir}/bin:".getenv('PATH'),
            'TEST_SCRIPT_DIR' => $dir,
            'TEST_SCRIPT_CALLS' => "{$dir}/calls",
            'PHP_BINARY' => $phpBinary ? "{$dir}/composer-php" : false,
        ]);
        $process->run();
        $calls = is_file("{$dir}/calls") ? file("{$dir}/calls", FILE_IGNORE_NEW_LINES) ?: [] : [];
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }

    return [$process, $calls];
}

it('clears the config, then runs the tests', function () {
    [$process, $calls] = runTestScript();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($calls)->toBe(['php artisan config:clear --ansi', 'php artisan test']);
});

it('passes its arguments to artisan test only', function () {
    [$process, $calls] = runTestScript(['tests/Feature/Webhooks/PixelforgeWebhookTest.php', '--filter=duplicate']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($calls)->toBe([
            'php artisan config:clear --ansi',
            'php artisan test tests/Feature/Webhooks/PixelforgeWebhookTest.php --filter=duplicate',
        ]);
});

it('runs no test when config:clear fails', function () {
    [$process, $calls] = runTestScript(failConfigClear: true);

    expect($process->getExitCode())->not->toBe(0)
        ->and($calls)->toBe(['php artisan config:clear --ansi']);
});

it('runs artisan with the php of PHP_BINARY', function () {
    [$process, $calls] = runTestScript(['--filter=duplicate'], phpBinary: true);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($calls)->toBe([
            'composer-php artisan config:clear --ansi',
            'composer-php artisan test --filter=duplicate',
        ]);
});
